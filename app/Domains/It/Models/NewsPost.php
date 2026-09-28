<?php

declare(strict_types=1);

namespace App\Domains\It\Models;

use App\Domains\It\Models\Concerns\HasLocalizedFields;
use App\Domains\It\Models\Concerns\PublishesContent;
use App\Domains\It\Models\Concerns\RefusesDemoRowsInProduction;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * News item. Visible once published AND `published_at` has passed
 * (scheduled posts stay hidden until then).
 *
 * @property ?Carbon $published_at
 */
class NewsPost extends ItModel
{
    use HasLocalizedFields;
    use PublishesContent;
    use RefusesDemoRowsInProduction;

    protected $table = 'news_posts';

    /** @var list<string> */
    protected array $localized = ['title', 'excerpt', 'body'];

    protected $fillable = ['slug', 'title', 'excerpt', 'body', 'published_at', 'cover_id', 'status'];

    protected $casts = ['published_at' => 'datetime'];

    /**
     * @param  Builder<static>  $query
     * @return Builder<static>
     */
    public function scopeVisible(Builder $query): Builder
    {
        return $query->published()->whereNotNull('published_at')->where('published_at', '<=', now());
    }

    /** @return BelongsTo<MediaAsset, $this> */
    public function cover(): BelongsTo
    {
        return $this->belongsTo(MediaAsset::class, 'cover_id');
    }

    /** @return list<string> */
    public function revalidationTags(): array
    {
        return ['collection:news', 'page:news', 'news:'.$this->slug];
    }
}
