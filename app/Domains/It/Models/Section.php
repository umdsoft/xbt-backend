<?php

declare(strict_types=1);

namespace App\Domains\It\Models;

use App\Domains\It\Models\Concerns\HasLocalizedFields;
use App\Domains\It\Models\Concerns\PublishesContent;
use App\Domains\It\Support\LocalizedText;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A block of a page. `data` is type-specific (CONTENT-MODEL.md "Section
 * types") and stored as-is; locale maps inside it are resolved by the API.
 *
 * @property int $id
 * @property int $page_id
 * @property string $key
 * @property string $type
 * @property array<string, mixed>|null $data
 */
class Section extends ItModel
{
    use HasLocalizedFields;
    use PublishesContent;

    /** @var array<string, string> type => label (CONTENT-MODEL.md) */
    public const TYPES = [
        'page_hero' => 'Page hero',
        'rich_text' => 'Rich text',
        'stats' => 'Stats (animated counters)',
        'benefits' => 'Benefits grid',
        'steps' => 'Steps',
        'comparison' => 'Comparison table',
        'cards' => 'Cards',
        'collection' => 'Collection (catalogue)',
        'faq' => 'FAQ list',
        'timeline' => 'Timeline',
        'gallery' => 'Gallery',
        'cta' => 'Call to action',
        'contact_form' => 'Contact form',
        'credits' => 'Image credits',
        'downloads' => 'Downloads',
        'scene' => '3D scene',
    ];

    public const COLLECTIONS = ['residents', 'partners', 'education', 'startups', 'companies', 'projects', 'events', 'news'];

    /**
     * Scenes the portal renders (`data.scene` of a `scene` section). `portrait`
     * (al-Khwārizmī in numerals) replaced the old `ecosystem` constellation.
     */
    public const SCENES = ['hero', 'algorithm', 'globe', 'portrait', 'heritage-object'];

    public const ICONS = [
        'tax', 'percent', 'office', 'salary', 'training', 'recruit', 'visa', 'bank', 'legal', 'talent',
        'search', 'calendar', 'globe', 'plane', 'clock', 'code', 'rocket', 'handshake', 'building',
        'graduation', 'language', 'shield', 'chart', 'map', 'mail',
    ];

    protected $table = 'sections';

    /** @var list<string> */
    protected array $localized = ['eyebrow', 'title', 'body'];

    protected $fillable = ['page_id', 'key', 'type', 'sort', 'eyebrow', 'title', 'body', 'data', 'status'];

    protected $casts = [
        'sort' => 'integer',
        'data' => 'array',
    ];

    /**
     * Why the data of a `scene` section cannot be rendered, or null when it
     * can: `data.scene` must name one of SCENES.
     *
     * @param  array<string, mixed>  $data
     */
    public static function sceneProblem(array $data): ?string
    {
        $scene = $data['scene'] ?? null;

        if (! is_string($scene) || ! in_array($scene, self::SCENES, true)) {
            return 'data.scene must be one of: '.implode(', ', self::SCENES).'.';
        }

        return null;
    }

    /** @return BelongsTo<Page, $this> */
    public function page(): BelongsTo
    {
        return $this->belongsTo(Page::class, 'page_id');
    }

    /** Includes locale maps nested in `data` (captions, item titles, ...). */
    public function isLocaleComplete(string $locale): bool
    {
        foreach ($this->localizedFields() as $field) {
            if (LocalizedText::fellBack($this->getAttribute($field), $locale)) {
                return false;
            }
        }

        $complete = true;
        LocalizedText::resolveDeep($this->data ?? [], $locale, $complete);

        return $complete;
    }

    /**
     * Fact ids referenced by `{{fact:id}}` / `{{fact:id|label}}` tokens in the
     * copy (any locale) and by `fact` keys anywhere inside `data`.
     *
     * @return list<string>
     */
    public function referencedFactIds(): array
    {
        $ids = [];

        foreach ($this->localizedFields() as $field) {
            foreach ((array) ($this->getAttribute($field) ?? []) as $text) {
                if (is_string($text) && preg_match_all('/\{\{\s*fact:([a-z0-9_.\-]+)\s*(?:\|[^}]*)?\}\}/i', $text, $m) > 0) {
                    array_push($ids, ...$m[1]);
                }
            }
        }

        $this->collectDataFacts($this->data ?? [], $ids);

        return array_values(array_unique($ids));
    }

    /** @param  list<string>  $ids */
    private function collectDataFacts(mixed $data, array &$ids): void
    {
        if (! is_array($data)) {
            if (is_string($data) && preg_match_all('/\{\{\s*fact:([a-z0-9_.\-]+)\s*(?:\|[^}]*)?\}\}/i', $data, $m) > 0) {
                array_push($ids, ...$m[1]);
            }

            return;
        }

        foreach ($data as $key => $value) {
            if ($key === 'fact' && is_string($value) && $value !== '') {
                $ids[] = $value;

                continue;
            }
            $this->collectDataFacts($value, $ids);
        }
    }

    /** @return list<string> */
    public function revalidationTags(): array
    {
        $slug = $this->page?->slug;

        return $slug === null ? ['*'] : ['page:'.$slug];
    }
}
