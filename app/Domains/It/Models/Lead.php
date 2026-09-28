<?php

declare(strict_types=1);

namespace App\Domains\It\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;

/**
 * Incoming request from the contact form ("Incoming requests" in the CMS).
 * The raw IP is never stored — only `ip_hash` (HMAC-SHA256 with the app key).
 *
 * Status workflow: new -> contacted -> qualified -> closed | spam
 * (spam/closed are terminal; spam may also be set from new/contacted).
 *
 * @property string $id
 * @property string $status
 * @property string $email
 * @property ?Carbon $crm_forwarded_at
 * @property Carbon $created_at
 */
class Lead extends ItModel
{
    use HasUuids;

    public const STATUS_NEW = 'new';

    public const STATUS_CONTACTED = 'contacted';

    public const STATUS_QUALIFIED = 'qualified';

    public const STATUS_CLOSED = 'closed';

    public const STATUS_SPAM = 'spam';

    /** @var array<string, list<string>> allowed next statuses */
    public const TRANSITIONS = [
        self::STATUS_NEW => [self::STATUS_CONTACTED, self::STATUS_SPAM, self::STATUS_CLOSED],
        self::STATUS_CONTACTED => [self::STATUS_QUALIFIED, self::STATUS_CLOSED, self::STATUS_SPAM],
        self::STATUS_QUALIFIED => [self::STATUS_CLOSED],
        self::STATUS_CLOSED => [],
        self::STATUS_SPAM => [],
    ];

    public const SECTORS = ['software', 'bpo', 'gamedev', 'ai', 'logistics_it', 'fintech', 'other'];

    public const TEAM_SIZES = ['1-10', '11-50', '51-200', '201-1000', '1000+'];

    public const INTERESTS = ['open_center', 'relocate_team', 'outsource', 'invest', 'partnership', 'other'];

    protected $table = 'leads';

    /** PII never copied into the audit log. */
    protected array $auditRedact = ['name', 'email', 'phone', 'message', 'call_request', 'ip_hash', 'notes', 'crm_last_error'];

    protected $fillable = [
        'company', 'country', 'sector', 'team_size', 'interest', 'name', 'email', 'phone',
        'call_request', 'message', 'locale', 'consent_at', 'ip_hash', 'status', 'notes',
    ];

    protected $casts = [
        'call_request' => 'array',
        'consent_at' => 'datetime',
        'crm_forwarded_at' => 'datetime',
        'crm_attempts' => 'integer',
    ];

    protected static function booted(): void
    {
        static::updating(function (Lead $lead): void {
            $from = (string) $lead->getOriginal('status');
            $to = (string) $lead->status;

            if ($lead->isDirty('status') && ! in_array($to, self::TRANSITIONS[$from] ?? [], true)) {
                throw ValidationException::withMessages([
                    'status' => "A request cannot move from \"{$from}\" to \"{$to}\".",
                ]);
            }
        });
    }

    /** @return array<string, string> */
    public static function statusOptions(): array
    {
        return [
            self::STATUS_NEW => 'New',
            self::STATUS_CONTACTED => 'Contacted',
            self::STATUS_QUALIFIED => 'Qualified',
            self::STATUS_CLOSED => 'Closed',
            self::STATUS_SPAM => 'Spam',
        ];
    }

    public function canMoveTo(string $status): bool
    {
        return $status === $this->status
            || in_array($status, self::TRANSITIONS[$this->status] ?? [], true);
    }

    public function isForwarded(): bool
    {
        return $this->crm_forwarded_at !== null;
    }
}
