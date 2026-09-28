<?php

declare(strict_types=1);

namespace App\Domains\It\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * Row of the append-only `it.audit_log` (a trigger blocks UPDATE/DELETE).
 * Deliberately not Auditable itself.
 *
 * @property Carbon $created_at
 */
class AuditEntry extends Model
{
    public const UPDATED_AT = null;

    protected $connection = 'it';

    protected $table = 'audit_log';

    protected $fillable = ['user_id', 'user_login', 'action', 'auditable_type', 'auditable_id', 'changes', 'ip'];

    protected $casts = [
        'changes' => 'array',
        'created_at' => 'datetime',
    ];
}
