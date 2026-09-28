<?php

declare(strict_types=1);

namespace App\Domains\It\Models;

use App\Domains\It\Models\Concerns\HasLocalizedFields;
use App\Domains\It\Models\Concerns\PublishesContent;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A site page (content/pages/<slug>.yaml). Copy lives in its sections.
 *
 * @property int $id
 * @property string $slug
 */
class Page extends ItModel
{
    use HasLocalizedFields;
    use PublishesContent;

    /** Slugs the frontend routes to (API-CONTRACT.md). */
    public const SLUGS = [
        'home', 'why-khorezm', 'it-park', 'residents', 'partners', 'education', 'startups',
        'companies', 'projects', 'events', 'news', 'heritage', 'soft-landing', 'contact', 'faq',
        'credits', 'privacy',
    ];

    protected $table = 'pages';

    /** @var list<string> */
    protected array $localized = ['title', 'seo_title', 'seo_description'];

    protected $fillable = ['slug', 'title', 'seo_title', 'seo_description', 'og_image_key', 'status', 'sort'];

    protected $casts = ['sort' => 'integer'];

    /** @return HasMany<Section, $this> */
    public function sections(): HasMany
    {
        return $this->hasMany(Section::class, 'page_id')->orderBy('sort')->orderBy('id');
    }

    /** @return list<string> */
    public function revalidationTags(): array
    {
        return ['page:'.$this->slug];
    }
}
