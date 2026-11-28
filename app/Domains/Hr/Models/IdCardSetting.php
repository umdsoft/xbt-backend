<?php

declare(strict_types=1);

namespace App\Domains\Hr\Models;

use App\Domains\Hr\Models\Concerns\BelongsToTenant;
use App\Domains\Hr\Services\IdCards\UzLatinTransliterator;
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

    public const DEFAULT_SIGNER_TITLE = 'HOKIM';

    public const DEFAULT_PREFIX = 'XVH';

    public const DEFAULT_ADDRESS = 'Xorazm viloyati, Urganch shahri, H.Olimjon ko‘chasi, 1-uy';

    public const DEFAULT_PHONE = '+998 62 222 11 11';

    public const DEFAULT_WEBSITE = 'www.xorazm.uz';

    public const DEFAULT_VALIDITY_YEARS = 3;

    protected $connection = 'hr';

    protected $table = 'id_card_settings';

    protected $fillable = [
        'hokimlik_id', 'organization_title', 'signer_title', 'signer_name', 'validity_years', 'logo_path',
        'card_number_prefix', 'address', 'phone', 'website', 'signature_path', 'seal_path',
    ];

    protected function casts(): array
    {
        return ['validity_years' => 'integer'];
    }

    /** Mavjud qator yoki (saqlanmagan) default qiymatli yangi obyekt. */
    public static function forHokimlik(string $hokimlikId): self
    {
        return static::query()->where('hokimlik_id', $hokimlikId)->first()
            ?? self::defaults($hokimlikId);
    }

    /** Saqlanmagan default qiymatli obyekt. */
    public static function defaults(string $hokimlikId): self
    {
        return new self([
            'hokimlik_id' => $hokimlikId,
            'organization_title' => null,
            'signer_title' => self::DEFAULT_SIGNER_TITLE,
            'signer_name' => '',
            'validity_years' => self::DEFAULT_VALIDITY_YEARS,
            'logo_path' => null,
            'card_number_prefix' => self::DEFAULT_PREFIX,
            'address' => self::DEFAULT_ADDRESS,
            'phone' => self::DEFAULT_PHONE,
            'website' => self::DEFAULT_WEBSITE,
            'signature_path' => null,
            'seal_path' => null,
        ]);
    }

    /** Sozlamada ko'rsatiladigan (lotin) sarlavha: sozlama yoki hokimlik nomining transliteratsiyasi. */
    public function displayOrganizationTitle(): string
    {
        if ($this->organization_title !== null && $this->organization_title !== '') {
            return $this->organization_title;
        }

        return (string) UzLatinTransliterator::transliterate($this->resolvedOrganizationTitle());
    }

    /** Sarlavha (kirill snapshot uchun): sozlama yoki hokimlik department nomi. */
    public function resolvedOrganizationTitle(): string
    {
        if ($this->organization_title !== null && $this->organization_title !== '') {
            return $this->organization_title;
        }

        return (string) Department::query()->whereKey($this->hokimlik_id)->value('name_cyr');
    }
}
