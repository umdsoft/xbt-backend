<?php

declare(strict_types=1);

namespace App\Domains\It\Models;

use App\Domains\It\Models\Concerns\HasLocalizedFields;
use App\Domains\It\Models\Concerns\PublishesContent;
use App\Domains\It\Models\Concerns\RefusesDemoRowsInProduction;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** University faculty, training centre or school (content/templates/education.csv). */
class EducationCenter extends ItModel
{
    use HasLocalizedFields;
    use PublishesContent;
    use RefusesDemoRowsInProduction;

    public const TYPES = ['university_faculty', 'training_center', 'school'];

    protected $table = 'education_centers';

    /** @var list<string> */
    protected array $localized = ['name'];

    protected $fillable = [
        'slug', 'name', 'type', 'district', 'programs', 'languages', 'graduates_per_year',
        'graduates_year', 'graduates_source', 'website', 'logo_id', 'publish_consent', 'status', 'sort',
    ];

    protected $casts = [
        'programs' => 'array',
        'languages' => 'array',
        'graduates_per_year' => 'integer',
        'graduates_year' => 'integer',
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
        return ['collection:education', 'page:education'];
    }
}
