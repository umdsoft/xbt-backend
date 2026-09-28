<?php

declare(strict_types=1);

namespace App\Domains\It\Models;

use App\Domains\It\Models\Concerns\HasLocalizedFields;
use App\Domains\It\Models\Concerns\PublishesContent;
use App\Domains\It\Models\Concerns\RefusesDemoRowsInProduction;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Partner organisation (content/templates/partners.csv). */
class Partner extends ItModel
{
    use HasLocalizedFields;
    use PublishesContent;
    use RefusesDemoRowsInProduction;

    public const TYPES = ['government', 'it_park', 'university', 'international_org', 'embassy', 'company'];

    protected $table = 'partners';

    /** @var list<string> */
    protected array $localized = ['name', 'description'];

    protected $fillable = [
        'slug', 'name', 'type', 'country', 'description', 'website', 'contact_person_public',
        'logo_id', 'publish_consent', 'status', 'sort',
    ];

    protected $casts = [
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
        return ['collection:partners', 'page:partners'];
    }
}
