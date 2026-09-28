<?php

declare(strict_types=1);

namespace App\Domains\It\Models;

use App\Domains\It\Models\Concerns\HasLocalizedFields;
use App\Domains\It\Models\Concerns\PublishesContent;
use App\Domains\It\Models\Concerns\RefusesDemoRowsInProduction;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Local startup (content/templates/startups.csv). */
class Startup extends ItModel
{
    use HasLocalizedFields;
    use PublishesContent;
    use RefusesDemoRowsInProduction;

    public const STAGES = ['idea', 'pre_seed', 'seed', 'series_a', 'growth'];

    public const LOOKING_FOR = ['investment', 'partner', 'pilot_customer'];

    protected $table = 'startups';

    /** @var list<string> */
    protected array $localized = ['description'];

    /** @var list<string> */
    protected array $auditRedact = ['contact_email'];

    protected $fillable = [
        'slug', 'name', 'stage', 'sector', 'team_size', 'founded_year', 'looking_for', 'description',
        'website', 'contact_email', 'logo_id', 'publish_consent', 'status', 'sort',
    ];

    protected $casts = [
        'team_size' => 'integer',
        'founded_year' => 'integer',
        'looking_for' => 'array',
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
        return ['collection:startups', 'page:startups'];
    }
}
