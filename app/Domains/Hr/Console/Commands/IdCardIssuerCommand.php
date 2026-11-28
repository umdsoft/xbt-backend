<?php

declare(strict_types=1);

namespace App\Domains\Hr\Console\Commands;

use App\Domains\Hr\Models\HrProfile;
use App\Domains\Hr\Services\Auth\CentralIdentitySync;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rules\Password;

/**
 * Guvohnoma beruvchi (global rol `guvohnoma-beruvchi`) hisobini yaratadi.
 *
 *   php artisan hr:id-card-issuer {login} [--name=] [--ask-password] [--reset-password]
 *
 * Markaziy `auth.users` + HR profil (`public.users`, bir xil UUID) + `xbt` tizimga kirish + rol.
 * Parol tasodifiy 16 belgili yaratiladi va FAQAT `storage/app/private/credentials/<login>.txt`
 * (0600) ga yoziladi — konsolga/logga CHIQMAYDI. `--ask-password` — parol interaktiv (yashirin, ikki marta)
 * so'raladi (argv/shell tarixida qolmaydi). Idempotent; parolni faqat yangi hisob yoki `--reset-password` almashtiradi.
 * Mavjud hisobda boshqa rol bo'lsa — rad etiladi (aralash rol privilegiya eskalatsiyasi).
 */
class IdCardIssuerCommand extends Command
{
    public const ROLE = 'guvohnoma-beruvchi';

    private const GENERATED_PASSWORD_LENGTH = 16;

    protected $signature = 'hr:id-card-issuer
        {login : Кириш логини (лотин ҳарф, рақам, . _ -)}
        {--name= : Тўлиқ исм (бўш бўлса логин)}
        {--ask-password : Паролни интерактив (яширин) киритиш; бўлмаса тасодифий яратилиб файлга ёзилади}
        {--reset-password : Мавжуд ҳисоб паролини алмаштириш}';

    protected $description = 'Гувоҳнома берувчи (global) ҳисобини яратади/тўлдиради';

    public function handle(CentralIdentitySync $sync): int
    {
        $login = trim((string) $this->argument('login'));
        if (preg_match('/^[a-zA-Z0-9][a-zA-Z0-9._-]{1,99}$/', $login) !== 1) {
            $this->error('Логин нотўғри (2–100 белги: лотин ҳарф, рақам, . _ -; ҳарф/рақам билан бошланади).');

            return self::FAILURE;
        }

        $roleExists = DB::connection('hr')->table('roles')->where('name', self::ROLE)->where('guard_name', 'web')->exists();
        if (! $roleExists) {
            $this->error('«'.self::ROLE.'» роли йўқ. Аввал миграцияни ишга туширинг (php artisan migrate).');

            return self::FAILURE;
        }

        $profile = HrProfile::withTrashed()->where('login', $login)->first();
        if ($profile !== null && $profile->trashed()) {
            $this->error("«{$login}» ҳисоби ўчирилган (архивда). Аввал тиклаш керак.");

            return self::FAILURE;
        }

        $authId = DB::connection('auth')->table('users')->where('login', $login)->value('id');
        if ($authId !== null && ($profile === null || (string) $authId !== (string) $profile->id)) {
            $this->error("«{$login}» логини марказий базада бошқа ҳисобга тегишли.");

            return self::FAILURE;
        }

        if ($profile !== null && $profile->getRoleNames()->diff([self::ROLE])->isNotEmpty()) {
            $this->error("«{$login}» ҳисобида бошқа роль(лар) бор: ".$profile->getRoleNames()->diff([self::ROLE])->implode(', ').'. Гувоҳнома берувчи роли фақат алоҳида ҳисобга берилади.');

            return self::FAILURE;
        }

        $name = trim((string) $this->option('name'));
        $isNew = $profile === null;
        $resetting = ! $isNew && (bool) $this->option('reset-password');

        $plain = null;
        $generated = false;
        if ($isNew || $resetting) {
            $generated = ! (bool) $this->option('ask-password');
            $plain = $generated ? $this->generatePassword() : $this->askPassword();
            if ($plain === null) {
                return self::FAILURE;
            }
        }

        $profile = DB::connection('hr')->transaction(function () use ($profile, $login, $name, $plain): HrProfile {
            if ($profile === null) {
                $profile = HrProfile::create([
                    'login' => $login,
                    'name' => $name !== '' ? $name : $login,
                    'password' => $plain,
                ]);
            } else {
                $changes = [];
                if ($name !== '') {
                    $changes['name'] = $name;
                }
                if ($plain !== null) {
                    $changes['password'] = $plain;
                }
                if ($changes !== []) {
                    $profile->update($changes);
                }
            }

            // Yangi yoki issuer-only profil (yuqorida tekshirilgan) — rol aniq bitta.
            $profile->syncRoles([self::ROLE]);

            return $profile;
        });

        // Parol yo'qolmasligi uchun fayl markaziy push'dan OLDIN yoziladi.
        $credentialsPath = ($plain !== null && $generated) ? $this->writeCredentials($login, $plain) : null;

        // Rol tayinlangandan keyin markaziy yozuv + `xbt` kirish (rol ustuni) yangilanadi.
        $pushFailed = false;
        try {
            $sync->push($profile->fresh());
        } catch (\Throwable $e) {
            report($e);
            $pushFailed = true;
            $this->error('Марказий идентификацияга ёзиш муваффақиятсиз ('.$e::class.'). HR профили сақланди — push’ни қайта ишга туширинг.');
        }

        $this->info(($isNew ? 'Ҳисоб яратилди' : 'Ҳисоб янгиланди').": {$login} (".self::ROLE.', тизим: '.CentralIdentitySync::SYSTEM_CODE.')');

        if ($credentialsPath !== null) {
            $this->line('Парол файлга ёзилди: '.$credentialsPath);
        } elseif ($plain !== null) {
            $this->line('Парол киритилган қиймат бўйича ўрнатилди (кўрсатилмайди).');
        } else {
            $this->line('Парол ўзгартирилмади (алмаштириш: --reset-password).');
        }

        return $pushFailed ? self::FAILURE : self::SUCCESS;
    }

    /** `--ask-password`: yashirin, ikki marta, siyosat bo'yicha. Xato bo'lsa null. */
    private function askPassword(): ?string
    {
        $first = (string) $this->secret('Парол');
        if ((string) $this->secret('Паролни тасдиқланг') !== $first) {
            $this->error('Пароллар мос келмади.');

            return null;
        }

        $check = Validator::make(['p' => $first], ['p' => [Password::min(12)->mixedCase()->numbers()->symbols()]]);
        if ($check->fails()) {
            $this->error('Парол талабга жавоб бермайди (≥12 белги, катта/кичик ҳарф, рақам, белги).');

            return null;
        }

        return $first;
    }

    /** Parol faqat shu fayl ichida (0600). Qaytaradi: fayl yo'li. */
    private function writeCredentials(string $login, string $password): string
    {
        $dir = storage_path('app/private/credentials');
        if (! is_dir($dir)) {
            mkdir($dir, 0700, true);
        }

        $path = $dir.DIRECTORY_SEPARATOR.$login.'.txt';
        $previous = umask(0077);
        try {
            file_put_contents($path, "login: {$login}\npassword: {$password}\ncreated: ".now()->toDateTimeString()."\n", LOCK_EX);
        } finally {
            umask($previous);
        }
        chmod($path, 0600);

        return $path;
    }

    /** Parol siyosatiga mos (katta/kichik/raqam/belgi) tasodifiy parol. */
    private function generatePassword(): string
    {
        $sets = ['ABCDEFGHJKLMNPQRSTUVWXYZ', 'abcdefghijkmnopqrstuvwxyz', '23456789', '!@#$%^&*-_=+'];
        $all = implode('', $sets);

        $chars = array_map(fn (string $set) => $set[random_int(0, strlen($set) - 1)], $sets);
        while (count($chars) < self::GENERATED_PASSWORD_LENGTH) {
            $chars[] = $all[random_int(0, strlen($all) - 1)];
        }
        for ($i = count($chars) - 1; $i > 0; $i--) {
            $j = random_int(0, $i);
            [$chars[$i], $chars[$j]] = [$chars[$j], $chars[$i]];
        }

        return implode('', $chars);
    }
}
