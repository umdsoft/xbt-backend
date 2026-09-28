<?php

declare(strict_types=1);

namespace App\Domains\It\Models;

use App\Domains\It\Models\Concerns\HasLocalizedFields;
use App\Domains\It\Models\Concerns\PublishesContent;
use App\Domains\It\Models\Concerns\RefusesDemoRowsInProduction;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * IT Park resident company in Khorezm (content/templates/residents.csv).
 * `size_bucket` is derived from employees_count on save.
 */
class Resident extends ItModel
{
    use HasLocalizedFields;
    use PublishesContent;
    use RefusesDemoRowsInProduction;

    /** @var list<string> filter values of `size` (API-CONTRACT.md) */
    public const SIZE_BUCKETS = ['1-10', '11-50', '51-200', '201+'];

    protected $table = 'residents';

    /** @var list<string> */
    protected array $localized = ['description'];

    /** @var list<string> */
    protected array $auditRedact = ['contact_email'];

    protected $fillable = [
        'slug', 'name', 'legal_name', 'it_park_resident_id', 'sector', 'sub_sector', 'employees_count',
        'export_markets', 'description', 'website', 'district', 'resident_since', 'logo_id',
        'contact_email', 'publish_consent', 'status', 'sort',
    ];

    protected $casts = [
        'employees_count' => 'integer',
        'export_markets' => 'array',
        'publish_consent' => 'boolean',
        'sort' => 'integer',
    ];

    protected static function booted(): void
    {
        static::saving(function (Resident $resident): void {
            $resident->size_bucket = self::sizeBucket($resident->employees_count);
            $resident->export_markets = $resident->export_markets === null ? null : array_values(array_unique(array_map(
                static fn ($code): string => strtoupper(trim((string) $code)),
                array_filter((array) $resident->export_markets, static fn ($code): bool => trim((string) $code) !== ''),
            )));
        });
    }

    public static function sizeBucket(?int $employees): ?string
    {
        return match (true) {
            $employees === null || $employees < 1 => null,
            $employees <= 10 => '1-10',
            $employees <= 50 => '11-50',
            $employees <= 200 => '51-200',
            default => '201+',
        };
    }

    /** @return BelongsTo<MediaAsset, $this> */
    public function logo(): BelongsTo
    {
        return $this->belongsTo(MediaAsset::class, 'logo_id');
    }

    /** @return list<string> */
    public function revalidationTags(): array
    {
        return ['collection:residents', 'page:residents'];
    }
}
