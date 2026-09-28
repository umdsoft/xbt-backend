<?php

declare(strict_types=1);

namespace App\Domains\It\Models;

use App\Domains\It\Support\ItAccess;
use App\Models\User;
use Filament\Auth\MultiFactor\App\Contracts\HasAppAuthentication;
use Filament\Auth\MultiFactor\App\Contracts\HasAppAuthenticationRecovery;
use Filament\Models\Contracts\FilamentUser;
use Filament\Panel;
use Illuminate\Database\Eloquent\Relations\HasOne;
use SensitiveParameter;

/**
 * CMS login identity (guard `it_admin`): the central `auth.users` row, seen
 * through the IT portal. Panel access requires an active account with an
 * it_* role in auth.user_system_access. TOTP secrets and recovery codes are
 * stored encrypted in `it.admin_security`, never on auth.users.
 */
class ItAdminUser extends User implements FilamentUser, HasAppAuthentication, HasAppAuthenticationRecovery
{
    public function security(): HasOne
    {
        return $this->hasOne(AdminSecurity::class, 'user_id', 'id');
    }

    public function canAccessPanel(Panel $panel): bool
    {
        return $panel->getId() === 'it' && app(ItAccess::class)->canEnterCms($this);
    }

    public function itRole(): ?string
    {
        return app(ItAccess::class)->roleFor($this);
    }

    public function getAppAuthenticationSecret(): ?string
    {
        return $this->security?->app_authentication_secret;
    }

    public function saveAppAuthenticationSecret(#[SensitiveParameter] ?string $secret): void
    {
        $this->storeSecurity(['app_authentication_secret' => $secret]);
    }

    public function getAppAuthenticationHolderName(): string
    {
        return (string) $this->login;
    }

    /** @return ?array<string> */
    public function getAppAuthenticationRecoveryCodes(): ?array
    {
        return $this->security?->app_authentication_recovery_codes;
    }

    /** @param  ?array<string>  $codes */
    public function saveAppAuthenticationRecoveryCodes(#[SensitiveParameter] ?array $codes): void
    {
        $this->storeSecurity(['app_authentication_recovery_codes' => $codes]);
    }

    /** @param  array<string, mixed>  $values */
    private function storeSecurity(array $values): void
    {
        $security = $this->security ?? new AdminSecurity(['user_id' => (string) $this->getKey()]);
        $security->fill($values)->save();

        $this->setRelation('security', $security);
    }
}
