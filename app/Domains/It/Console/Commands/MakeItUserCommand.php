<?php

declare(strict_types=1);

namespace App\Domains\It\Console\Commands;

use App\Domains\It\Services\ItUserService;
use App\Domains\It\Support\ItAccess;
use Illuminate\Console\Command;
use Illuminate\Validation\ValidationException;

/**
 * Grants the IT portal CMS to a central account (creates it if missing).
 *
 *   php artisan it:make-user jdoe --role=it_editor --name="John Doe"
 *
 * Without --password a strong password is generated for a NEW account and
 * shown once. An existing account keeps its (SSO) password.
 */
final class MakeItUserCommand extends Command
{
    protected $signature = 'it:make-user
        {login : Central login (auth.users.login)}
        {--role=it_editor : it_admin | it_editor | it_viewer}
        {--name= : Full name (new accounts)}
        {--password= : Password for a NEW account (min 12 chars); generated when omitted}';

    protected $description = 'Grant the IT portal CMS (system "it") to an existing or new central user';

    public function handle(ItUserService $users): int
    {
        try {
            $result = $users->grant(
                (string) $this->argument('login'),
                (string) $this->option('role'),
                $this->option('name') === null ? null : (string) $this->option('name'),
                $this->option('password') === null ? null : (string) $this->option('password'),
            );
        } catch (ValidationException $e) {
            foreach ($e->errors() as $messages) {
                foreach ($messages as $message) {
                    $this->error($message);
                }
            }
            $this->line('Roles: '.implode(', ', ItAccess::ROLES));

            return self::FAILURE;
        }

        $this->info($result['created'] ? 'Account created and granted.' : 'Existing account granted.');
        $this->line('  ID:    '.$result['user']->id);
        $this->line('  Login: '.$result['user']->login);
        $this->line('  Role:  '.$this->option('role'));

        if ($result['password'] !== null && $this->option('password') === null) {
            $this->line('  Password: '.$result['password']);
            $this->warn('The password is shown ONCE — store it safely. MFA (TOTP) is set up at first CMS login.');
        } elseif (! $result['created'] && $this->option('password') !== null) {
            $this->warn('--password ignored: an existing central account keeps its SSO password.');
        }

        return self::SUCCESS;
    }
}
