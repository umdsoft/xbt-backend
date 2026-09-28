<?php

declare(strict_types=1);

namespace App\Domains\It\Services;

use App\Domains\It\Support\ItAccess;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Grants the `it` system (with an it_* role) to a central auth.users account,
 * creating the account when it does not exist.
 *
 * An EXISTING central account's password is never changed here: it is the
 * user's SSO password for every other system too.
 */
final class ItUserService
{
    public const MIN_PASSWORD = 12;

    public function __construct(private readonly ItAccess $access) {}

    /**
     * @return array{user: User, created: bool, password: ?string}
     *                                                             password = the plain password of a NEW account (generated or given)
     */
    public function grant(string $login, string $role, ?string $name = null, ?string $password = null): array
    {
        $login = trim($login);

        $errors = [];
        if (preg_match('/^[a-zA-Z0-9._-]{3,100}$/', $login) !== 1) {
            $errors['login'] = 'Login: 3-100 characters, letters, digits, dot, dash, underscore.';
        }
        if (! in_array($role, ItAccess::ROLES, true)) {
            $errors['role'] = 'Role must be one of: '.implode(', ', ItAccess::ROLES).'.';
        }
        if ($password !== null && mb_strlen($password) < self::MIN_PASSWORD) {
            $errors['password'] = 'Password must be at least '.self::MIN_PASSWORD.' characters.';
        }
        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }

        $systemId = DB::connection('auth')->table('systems')->where('code', ItAccess::SYSTEM_CODE)->value('id');
        if ($systemId === null) {
            throw ValidationException::withMessages([
                'system' => 'System "it" is not registered: run `php artisan db:seed --class=SystemsSeeder` first.',
            ]);
        }

        return DB::connection('auth')->transaction(function () use ($login, $role, $name, $password, $systemId): array {
            $user = User::query()->withTrashed()->where('login', $login)->first();
            $created = false;
            $plain = null;

            if ($user?->trashed()) {
                throw ValidationException::withMessages(['login' => "Account {$login} is deleted; restore it centrally first."]);
            }

            if ($user === null) {
                $plain = $password ?? self::generatePassword();
                $user = User::query()->create([
                    'login' => $login,
                    'name' => $name !== null && trim($name) !== '' ? trim($name) : $login,
                    'password' => $plain,
                    'is_active' => true,
                ]);
                $created = true;
            }

            $now = now();
            $table = DB::connection('auth')->table('user_system_access');
            $existing = $table->where('user_id', $user->id)->where('system_id', $systemId)->first();

            if ($existing === null) {
                $table->insert([
                    'id' => (string) Str::uuid(),
                    'user_id' => $user->id,
                    'system_id' => $systemId,
                    'role' => $role,
                    'is_active' => true,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
            } else {
                $table->where('id', $existing->id)->update(['role' => $role, 'is_active' => true, 'updated_at' => $now]);
            }

            $this->access->forget($user);

            return ['user' => $user, 'created' => $created, 'password' => $plain];
        });
    }

    /** Strong random password (letters, digits, symbols; no ambiguous characters). */
    public static function generatePassword(int $length = 20): string
    {
        $alphabet = 'ABCDEFGHJKLMNPQRSTUVWXYZabcdefghijkmnopqrstuvwxyz23456789!@#%^*-_=+';
        $max = strlen($alphabet) - 1;
        $out = '';
        for ($i = 0; $i < $length; $i++) {
            $out .= $alphabet[random_int(0, $max)];
        }

        return $out;
    }
}
