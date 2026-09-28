<?php

declare(strict_types=1);

namespace App\Domains\It\Models;

use App\Domains\It\Models\Concerns\HasLocalizedFields;
use App\Domains\It\Models\Concerns\PublishesContent;
use App\Domains\It\Models\Concerns\RefusesDemoRowsInProduction;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * Delegation, forum, hackathon or online meeting (content/templates/events.csv).
 * `gallery` holds media_asset ids in display order.
 *
 * @property Carbon $starts_at
 * @property ?Carbon $ends_at
 */
class Event extends ItModel
{
    use HasLocalizedFields;
    use PublishesContent;
    use RefusesDemoRowsInProduction;

    public const TYPES = ['delegation', 'forum', 'hackathon', 'online_meeting'];

    public const FORMATS = ['offline', 'online', 'hybrid'];

    protected $table = 'events';

    /** @var list<string> */
    protected array $localized = ['title', 'description'];

    protected $fillable = [
        'slug', 'title', 'type', 'starts_at', 'ends_at', 'city', 'format', 'description',
        'registration_url', 'cover_id', 'gallery', 'status', 'sort',
    ];

    protected $casts = [
        'starts_at' => 'datetime',
        'ends_at' => 'datetime',
        'gallery' => 'array',
        'sort' => 'integer',
    ];

    /** @return BelongsTo<MediaAsset, $this> */
    public function cover(): BelongsTo
    {
        return $this->belongsTo(MediaAsset::class, 'cover_id');
    }

    /**
     * Published gallery assets in the stored order.
     *
     * @return Collection<int, MediaAsset>
     */
    public function galleryAssets(): Collection
    {
        $ids = $this->galleryIds();
        if ($ids === []) {
            return collect();
        }

        $assets = $this->relationLoaded('galleryAssets')
            ? $this->getRelation('galleryAssets')
            : MediaAsset::query()->published()->whereIn('id', $ids)->get()->keyBy('id');

        return collect($ids)->map(fn (int $id) => $assets->get($id))->filter()->values();
    }

    /** @return list<int> */
    public function galleryIds(): array
    {
        return array_values(array_filter(array_map('intval', (array) ($this->gallery ?? []))));
    }

    /**
     * One query for the galleries of many events (public list).
     *
     * @param  iterable<Event>  $events
     */
    public static function preloadGalleries(iterable $events): void
    {
        $events = collect($events);
        $ids = $events->flatMap(fn (Event $e): array => $e->galleryIds())->unique()->values()->all();
        $assets = $ids === [] ? collect() : MediaAsset::query()->published()->whereIn('id', $ids)->get()->keyBy('id');

        $events->each(fn (Event $e) => $e->setRelation('galleryAssets', $assets));
    }

    /** @return list<string> */
    public function revalidationTags(): array
    {
        return ['collection:events', 'page:events', 'events:'.$this->slug];
    }
}
