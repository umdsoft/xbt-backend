<?php

declare(strict_types=1);

namespace App\Domains\It\Models;

/**
 * TOTP secret + recovery codes (already hashed by Filament) of one CMS admin,
 * encrypted at rest with the app key. Lives in `it`, never on auth.users.
 *
 * @property string $user_id
 * @property ?string $app_authentication_secret
 * @property ?array<int, string> $app_authentication_recovery_codes
 */
class AdminSecurity extends ItModel
{
    protected $table = 'admin_security';

    protected $primaryKey = 'user_id';

    protected $keyType = 'string';

    public $incrementing = false;

    /** Secrets never reach the audit log — only the fact that they changed. */
    protected array $auditRedact = ['app_authentication_secret', 'app_authentication_recovery_codes'];

    protected $fillable = ['user_id', 'app_authentication_secret', 'app_authentication_recovery_codes'];

    protected $hidden = ['app_authentication_secret', 'app_authentication_recovery_codes'];

    protected $casts = [
        'app_authentication_secret' => 'encrypted',
        'app_authentication_recovery_codes' => 'encrypted:array',
    ];
}
