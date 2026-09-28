<?php

declare(strict_types=1);

namespace App\Domains\It\Models;

use App\Domains\It\Models\Concerns\HasLocalizedFields;
use App\Domains\It\Models\Concerns\PublishesContent;
use App\Domains\It\Models\Concerns\RefusesDemoRowsInProduction;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Company already operating in Khorezm (content/templates/companies.csv).
 * Not to be confused with the Outreach CRM lead company (advisor domain).
 */
class Company extends ItModel
{
    use HasLocalizedFields;
    use PublishesContent;
    use RefusesDemoRowsInProduction;

    protected $table = 'companies';

    /** @var list<string> */
    protected array $localized = ['description'];

    protected $fillable = [
        'slug', 'name', 'sector', 'employees_count', 'description', 'website', 'logo_id',
        'publish_consent', 'status', 'sort',
    ];

    protected $casts = [
        'employees_count' => 'integer',
        'publish_consent' => 'boolean',
        'sort' => 'integer',
    ];

    /** @return BelongsTo<MediaAsset, $this> */
    public function logo(): BelongsTo
    {
        return $this->belongsTo(MediaAsset::class, 'logo_id');
    }

    /** @return list<string> */
    public function revalidationTags(): array
    {
        return ['collection:companies', 'page:companies'];
    }
}
