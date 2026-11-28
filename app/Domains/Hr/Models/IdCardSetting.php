<?php

declare(strict_types=1);

namespace App\Domains\Hr\Models;

use App\Domains\Hr\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/**
 * Hokimlik uchun guvohnoma sozlamalari (har hokimlikka bitta qator).
 */
class IdCardSetting extends Model
{
    use BelongsToTenant;
    use HasUuids;

    public const TENANT_COLUMN = 'hokimlik_id';

    public const DEFAULT_SIGNER_TITLE = 'Ҳоким';

    public const DEFAULT_VALIDITY_YEARS = 3;

    protected $connection = 'hr';

    protected $table = 'id_card_settings';

    protected $fillable = [
        'hokimlik_id', 'organization_title', 'signer_title', 'signer_name', 'validity_years', 'logo_path',
    ];

    protected function casts(): array
    {
        return ['validity_years' => 'integer'];
    }

    /** Mavjud qator yoki (saqlanmagan) default qiymatli yangi obyekt. */
    public static function forHokimlik(string $hokimlikId): self
    {
        return static::query()->where('hokimlik_id', $hokimlikId)->first()
            ?? new self([
                'hokimlik_id' => $hokimlikId,
                'organization_title' => null,
                'signer_title' => self::DEFAULT_SIGNER_TITLE,
                'signer_name' => '',
                'validity_years' => self::DEFAULT_VALIDITY_YEARS,
                'logo_path' => null,
            ]);
    }

    /** Sarlavha: sozlama yoki hokimlik department nomi. */
    public function resolvedOrganizationTitle(): string
    {
        if ($this->organization_title !== null && $this->organization_title !== '') {
            return $this->organization_title;
        }

        return (string) Department::query()->whereKey($this->hokimlik_id)->value('name_cyr');
    }
}
