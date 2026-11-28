<?php

declare(strict_types=1);

namespace App\Domains\Hr\Models;

use App\Domains\Hr\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

/**
 * Xizmat guvohnomasi. TENANT = hokimlik_id.
 *
 * `status` faqat active|revoked|lost saqlanadi; muddati o'tish `expires_at`
 * dan hisoblanadi (effectiveStatus()).
 */
class IdCard extends Model
{
    use BelongsToTenant;
    use HasUuids;

    public const TENANT_COLUMN = 'hokimlik_id';

    public const STATUS_ACTIVE = 'active';

    public const STATUS_REVOKED = 'revoked';

    public const STATUS_LOST = 'lost';

    public const EFFECTIVE_EXPIRED = 'expired';

    /** Filtr qiymati (saqlanmaydi): active va muddati `expiry_warning_days` ichida tugaydi. */
    public const FILTER_EXPIRING = 'expiring';

    protected $connection = 'hr';

    protected $table = 'employee_id_cards';

    protected $fillable = [
        'hokimlik_id', 'employee_id', 'card_number', 'issued_at', 'expires_at',
        'status', 'revoked_at', 'revoke_reason', 'verify_token',
        'snap_last_name', 'snap_first_name', 'snap_middle_name',
        'snap_position', 'snap_department', 'snap_organization',
        'snap_signer_title', 'snap_signer_name',
        'snap_last_name_lat', 'snap_first_name_lat', 'snap_middle_name_lat',
        'snap_position_lat', 'snap_department_lat', 'snap_organization_lat',
        'snap_signature_path', 'snap_seal_path',
        'issued_by', 'printed_count', 'last_printed_at',
    ];

    protected function casts(): array
    {
        return [
            'issued_at' => 'date',
            'expires_at' => 'date',
            'revoked_at' => 'datetime',
            'last_printed_at' => 'datetime',
            'printed_count' => 'integer',
        ];
    }

    public function effectiveStatus(): string
    {
        if ($this->status === self::STATUS_ACTIVE && $this->employee?->trashed()) {
            return self::STATUS_REVOKED;
        }

        if ($this->status === self::STATUS_ACTIVE && $this->expires_at->lt(today())) {
            return self::EFFECTIVE_EXPIRED;
        }

        return $this->status;
    }

    public static function warningDays(): int
    {
        return max(0, (int) config('hr.id_card.expiry_warning_days', 30));
    }

    /** Muddat tugashigacha qolgan kun (active/expired uchun; manfiy = o'tgan), boshqasida null. */
    public function daysLeft(): ?int
    {
        if (! in_array($this->effectiveStatus(), [self::STATUS_ACTIVE, self::EFFECTIVE_EXPIRED], true)) {
            return null;
        }

        return (int) today()->diffInDays($this->expires_at->copy()->startOfDay(), false);
    }

    /** Active va muddati tugashiga ogohlantirish kunlari qolgan. */
    public function isExpiringSoon(): bool
    {
        $left = $this->daysLeft();

        return $this->effectiveStatus() === self::STATUS_ACTIVE && $left !== null && $left <= self::warningDays();
    }

    /** Filtr: active|expired|expiring|revoked|lost (effective_status bo'yicha). */
    public function scopeEffectiveStatus(Builder $query, string $status): Builder
    {
        return match ($status) {
            self::STATUS_ACTIVE => $query->where('status', self::STATUS_ACTIVE)->whereDate('expires_at', '>=', today()),
            self::EFFECTIVE_EXPIRED => $query->where('status', self::STATUS_ACTIVE)->whereDate('expires_at', '<', today()),
            self::FILTER_EXPIRING => $query->where('status', self::STATUS_ACTIVE)
                ->whereDate('expires_at', '>=', today())
                ->whereDate('expires_at', '<=', today()->addDays(self::warningDays())),
            default => $query->where('status', $status),
        };
    }

    /** @return BelongsTo<Employee, $this> */
    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class)->withTrashed();
    }

    /** Kartaning O'Z hokimligi sozlamasi (logo uchun). */
    public function setting(): HasOne
    {
        return $this->hasOne(IdCardSetting::class, 'hokimlik_id', 'hokimlik_id');
    }

    /** @return HasMany<IdCardEvent, $this> */
    public function events(): HasMany
    {
        return $this->hasMany(IdCardEvent::class, 'card_id')->orderByDesc('created_at');
    }
}
