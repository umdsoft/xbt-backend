<?php

declare(strict_types=1);

namespace App\Domains\It\Database\Seeders;

use App\Domains\It\Services\ItUserService;
use App\Domains\It\Support\ItAccess;
use App\Models\User;
use Illuminate\Database\Seeder;
use RuntimeException;

/**
 * LOCAL ONLY: dev CMS accounts for each role + the demo catalogue.
 *
 *   php artisan db:seed --class="App\Domains\It\Database\Seeders\ItDevSeeder"
 *
 * Password: IT_SEED_PASSWORD, or a generated one (printed once). Credentials
 * are also written to it.dev_credentials_file (IT_DEV_CREDENTIALS_FILE; default
 * ../it-dev-hisoblar.txt next to the platform checkout, outside every repository).
 */
final class ItDevSeeder extends Seeder
{
    /** @var array<string, string> login => role */
    public const ACCOUNTS = [
        'it_admin_dev' => ItAccess::ADMIN,
        'it_editor_dev' => ItAccess::EDITOR,
        'it_viewer_dev' => ItAccess::VIEWER,
    ];

    public function run(ItUserService $users): void
    {
        if (! app()->environment('local')) {
            throw new RuntimeException('ItDevSeeder runs only with APP_ENV=local.');
        }

        $password = (string) (config('it.seed_password') ?: ItUserService::generatePassword());
        if (mb_strlen($password) < ItUserService::MIN_PASSWORD) {
            throw new RuntimeException('IT_SEED_PASSWORD must be at least '.ItUserService::MIN_PASSWORD.' characters.');
        }

        $lines = [];
        foreach (self::ACCOUNTS as $login => $role) {
            $result = $users->grant($login, $role, 'IT portal '.ItAccess::ROLE_NAMES[$role].' (dev)', $password);

            // Dedicated dev accounts: keep their password in sync with this run.
            if (! $result['created']) {
                User::query()->whereKey($result['user']->id)->first()?->forceFill(['password' => $password])->save();
            }

            $lines[] = sprintf('%-15s %-10s %s', $login, $role, $password);
        }

        $this->writeCredentials($lines);

        $this->command?->info('IT dev accounts ready (MFA is set up at first login):');
        foreach ($lines as $line) {
            $this->command?->line('  '.$line);
        }

        $this->call(ItDemoCatalogueSeeder::class);
    }

    /** @param  list<string>  $lines */
    private function writeCredentials(array $lines): void
    {
        $file = (string) config('it.dev_credentials_file');
        $url = rtrim((string) config('app.url'), '/').'/'.trim((string) config('it.admin_path'), '/');

        $content = implode(PHP_EOL, [
            'IT portal CMS — LOCAL DEV accounts (never use in production)',
            'Generated: '.now()->toDateTimeString().' UTC',
            'Panel: '.$url,
            'MFA (TOTP) enrolment is required at first login.',
            '',
            sprintf('%-15s %-10s %s', 'login', 'role', 'password'),
            ...$lines,
            '',
        ]);

        if (@file_put_contents($file, $content) === false) {
            $this->command?->warn("Could not write {$file}");
        }
    }
}
