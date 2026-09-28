<?php

declare(strict_types=1);

namespace App\Domains\It\Models;

use App\Domains\It\Models\Concerns\HasLocalizedFields;
use App\Domains\It\Models\Concerns\PublishesContent;
use App\Domains\It\Models\Concerns\RefusesDemoRowsInProduction;

/** Investment project (content/templates/projects.csv). */
class Project extends ItModel
{
    use HasLocalizedFields;
    use PublishesContent;
    use RefusesDemoRowsInProduction;

    public const STAGES = ['concept', 'feasibility', 'ready', 'in_progress'];

    protected $table = 'projects';

    /** @var list<string> */
    protected array $localized = ['title', 'description'];

    /** @var list<string> */
    protected array $auditRedact = ['contact'];

    protected $fillable = [
        'slug', 'title', 'sector', 'investment_required_usd', 'stage', 'location', 'land_or_building',
        'description', 'contact', 'source_document', 'publish_consent', 'status', 'sort',
    ];

    protected $casts = [
        'investment_required_usd' => 'integer',
        'publish_consent' => 'boolean',
        'sort' => 'integer',
    ];

    /** @return list<string> */
    public function revalidationTags(): array
    {
        return ['collection:projects', 'page:projects'];
    }
}
