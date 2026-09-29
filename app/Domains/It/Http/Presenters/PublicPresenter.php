<?php

declare(strict_types=1);

namespace App\Domains\It\Http\Presenters;

use App\Domains\It\Models\Company;
use App\Domains\It\Models\EducationCenter;
use App\Domains\It\Models\Event;
use App\Domains\It\Models\Fact;
use App\Domains\It\Models\Faq;
use App\Domains\It\Models\MediaAsset;
use App\Domains\It\Models\NewsPost;
use App\Domains\It\Models\Page;
use App\Domains\It\Models\Partner;
use App\Domains\It\Models\Project;
use App\Domains\It\Models\Resident;
use App\Domains\It\Models\Section;
use App\Domains\It\Models\Startup;
use App\Domains\It\Support\FactValueParser;
use App\Domains\It\Support\LocalizedText;
use DateTimeInterface;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Storage;

/**
 * Public API shapes (API-CONTRACT.md). Translatable fields come back as plain
 * strings for the requested locale (fallback `en`) plus `locale_complete`.
 * Internal columns (contact e-mails, consent flags, notes) are never exposed.
 */
final class PublicPresenter
{
    public function __construct(private readonly string $locale) {}

    /** @return array<string, mixed>|null */
    public function media(?MediaAsset $asset): ?array
    {
        if ($asset === null || ! $asset->isPublished()) {
            return null;
        }

        [$url, $variants] = $asset->disk === MediaAsset::DISK_STATIC
            ? $this->staticImage($asset)
            : [Storage::disk(MediaAsset::DISK_UPLOAD)->url($asset->path), ['avif' => [], 'webp' => [], 'jpg' => []]];

        return [
            'id' => $asset->id,
            'key' => $asset->key,
            'url' => $url,
            'variants' => $variants,
            'width' => $asset->width,
            'height' => $asset->height,
            'alt' => $asset->localized('alt', $this->locale),
            'author' => $asset->author,
            'license' => $asset->license,
            'license_url' => $asset->license_url,
            'source_url' => $asset->source_url,
            'commons_title' => $asset->commons_title,
            'place' => $asset->place,
            'modifications' => $asset->modifications,
            'attribution' => $asset->attribution,
            'locale_complete' => $asset->isLocaleComplete($this->locale),
        ];
    }

    /** @return array<string, mixed> */
    public function fact(Fact $fact): array
    {
        return [
            'key' => $fact->id,
            'value' => $fact->localized('value', $this->locale),
            'number' => FactValueParser::toJsonNumber($fact->number),
            'prefix' => (string) $fact->prefix,
            'suffix' => (string) $fact->suffix,
            'label' => $fact->localized('label', $this->locale),
            'source' => $fact->source,
            'source_title' => $fact->source_title,
            'source_url' => $fact->source_url,
            'valid_as_of' => $fact->valid_as_of,
            'scope' => $fact->scope,
            'category' => $fact->category,
            'locale_complete' => $fact->isLocaleComplete($this->locale),
        ];
    }

    /**
     * @param  Collection<int, Section>  $sections  published, ordered
     * @param  Collection<string, Fact>  $facts  published facts keyed by id
     * @return array<string, mixed>
     */
    public function page(Page $page, Collection $sections, Collection $facts): array
    {
        $updated = $sections->pluck('updated_at')->push($page->updated_at)->filter()->max();

        return [
            'page' => [
                'slug' => $page->slug,
                'title' => $page->localized('title', $this->locale),
                'seo_title' => $page->localized('seo_title', $this->locale),
                'seo_description' => $page->localized('seo_description', $this->locale),
                'og_image_key' => $page->og_image_key,
                'updated_at' => $this->iso($updated),
                'locale_complete' => $page->isLocaleComplete($this->locale),
            ],
            'sections' => $sections->map(fn (Section $s): array => $this->section($s, $facts))->values()->all(),
        ];
    }

    /**
     * @param  Collection<string, Fact>  $facts
     * @return array<string, mixed>
     */
    public function section(Section $section, Collection $facts): array
    {
        $complete = $section->isLocaleComplete($this->locale);
        $dataComplete = true;
        $data = LocalizedText::resolveDeep($section->data ?? [], $this->locale, $dataComplete);

        $referenced = collect($section->referencedFactIds())
            ->map(fn (string $id) => $facts->get($id))
            ->filter()
            ->map(fn (Fact $fact): array => $this->fact($fact))
            ->values()
            ->all();

        return [
            'key' => $section->key,
            'type' => $section->type,
            'sort' => $section->sort,
            'eyebrow' => $section->localized('eyebrow', $this->locale),
            'title' => $section->localized('title', $this->locale),
            'body' => $section->localized('body', $this->locale),
            'data' => $data === [] ? (object) [] : $data,
            'facts' => $referenced,
            'locale_complete' => $complete && $dataComplete,
        ];
    }

    /** @return array<string, mixed> */
    public function resident(Resident $r): array
    {
        return [
            'id' => $r->id,
            'slug' => $r->slug,
            'name' => $r->name,
            'sector' => $r->sector,
            'sub_sector' => $r->sub_sector,
            'employees_count' => $r->employees_count,
            'size_bucket' => $r->size_bucket,
            'export_markets' => array_values($r->export_markets ?? []),
            'description' => $r->localized('description', $this->locale),
            'website' => $r->website,
            'district' => $r->district,
            'resident_since' => $r->resident_since,
            'logo' => $this->media($r->logo),
            'locale_complete' => $r->isLocaleComplete($this->locale),
        ];
    }

    /** @return array<string, mixed> */
    public function partner(Partner $p): array
    {
        return [
            'id' => $p->id,
            'name' => $p->localized('name', $this->locale),
            'type' => $p->type,
            'country' => $p->country,
            'description' => $p->localized('description', $this->locale),
            'website' => $p->website,
            'logo' => $this->media($p->logo),
            'locale_complete' => $p->isLocaleComplete($this->locale),
        ];
    }

    /** @return array<string, mixed> */
    public function education(EducationCenter $e): array
    {
        return [
            'id' => $e->id,
            'name' => $e->localized('name', $this->locale),
            'type' => $e->type,
            'district' => $e->district,
            'programs' => array_values($e->programs ?? []),
            'languages' => array_values($e->languages ?? []),
            'graduates_per_year' => $e->graduates_per_year,
            'graduates_year' => $e->graduates_year,
            'graduates_source' => $e->graduates_source,
            'website' => $e->website,
            'logo' => $this->media($e->logo),
            'locale_complete' => $e->isLocaleComplete($this->locale),
        ];
    }

    /** @return array<string, mixed> */
    public function startup(Startup $s): array
    {
        return [
            'id' => $s->id,
            'slug' => $s->slug,
            'name' => $s->name,
            'stage' => $s->stage,
            'sector' => $s->sector,
            'team_size' => $s->team_size,
            'founded_year' => $s->founded_year,
            'looking_for' => array_values($s->looking_for ?? []),
            'description' => $s->localized('description', $this->locale),
            'website' => $s->website,
            'logo' => $this->media($s->logo),
            'locale_complete' => $s->isLocaleComplete($this->locale),
        ];
    }

    /** @return array<string, mixed> */
    public function company(Company $c): array
    {
        return [
            'id' => $c->id,
            'slug' => $c->slug,
            'name' => $c->name,
            'sector' => $c->sector,
            'employees_count' => $c->employees_count,
            'description' => $c->localized('description', $this->locale),
            'website' => $c->website,
            'logo' => $this->media($c->logo),
            'locale_complete' => $c->isLocaleComplete($this->locale),
        ];
    }

    /** @return array<string, mixed> */
    public function project(Project $p): array
    {
        return [
            'id' => $p->id,
            'slug' => $p->slug,
            'title' => $p->localized('title', $this->locale),
            'sector' => $p->sector,
            'investment_required_usd' => $p->investment_required_usd,
            'stage' => $p->stage,
            'location' => $p->location,
            'description' => $p->localized('description', $this->locale),
            'locale_complete' => $p->isLocaleComplete($this->locale),
        ];
    }

    /** @return array<string, mixed> */
    public function event(Event $e): array
    {
        return [
            'id' => $e->id,
            'slug' => $e->slug,
            'title' => $e->localized('title', $this->locale),
            'type' => $e->type,
            'starts_at' => $this->iso($e->starts_at),
            'ends_at' => $this->iso($e->ends_at),
            'city' => $e->city,
            'format' => $e->format,
            'description' => $e->localized('description', $this->locale),
            'registration_url' => $e->registration_url,
            'cover' => $this->media($e->cover),
            'gallery' => $e->galleryAssets()->map(fn (MediaAsset $a) => $this->media($a))->filter()->values()->all(),
            'locale_complete' => $e->isLocaleComplete($this->locale),
        ];
    }

    /** @return array<string, mixed> */
    public function news(NewsPost $n, bool $withBody = false): array
    {
        $out = [
            'id' => $n->id,
            'slug' => $n->slug,
            'title' => $n->localized('title', $this->locale),
            'excerpt' => $n->localized('excerpt', $this->locale),
            'published_at' => $this->iso($n->published_at),
            'cover' => $this->media($n->cover),
        ];

        if ($withBody) {
            $out['body'] = $n->localized('body', $this->locale);
        }

        $out['locale_complete'] = $withBody
            ? $n->isLocaleComplete($this->locale)
            : ! LocalizedText::fellBack($n->title, $this->locale) && ! LocalizedText::fellBack($n->excerpt, $this->locale);

        return $out;
    }

    /** @return array<string, mixed> */
    public function faq(Faq $f): array
    {
        return [
            'id' => $f->id,
            // Stable content key (faq.yaml) — the site builds #anchors from it.
            'key' => $f->key,
            'question' => $f->localized('question', $this->locale),
            'answer' => $f->localized('answer', $this->locale),
            'category' => $f->category,
            'sort' => $f->sort,
            'locale_complete' => $f->isLocaleComplete($this->locale),
        ];
    }

    /** @param  Collection<int, Model>  $rows */
    public static function facetCounts(Collection $rows, string $attribute): array
    {
        return $rows->flatMap(function (Model $row) use ($attribute): array {
            $value = $row->getAttribute($attribute);

            return is_array($value) ? array_values($value) : [$value];
        })
            ->filter(static fn ($v): bool => $v !== null && $v !== '')
            ->countBy()
            ->sortKeys()
            ->map(static fn (int $count, $value): array => ['value' => (string) $value, 'count' => $count])
            ->values()
            ->all();
    }

    /**
     * Seed image: base name + width variants shipped by the frontend.
     *
     * @return array{0: string, 1: array{avif: list<string>, webp: list<string>}}
     */
    private function staticImage(MediaAsset $asset): array
    {
        $prefix = rtrim((string) config('it.media.static_prefix', '/img'), '/');
        $widths = array_values(array_filter(
            (array) config('it.media.static_widths', [640, 960, 1280, 1920]),
            static fn (int $w): bool => $asset->width === null || $w <= $asset->width,
        ));
        if ($widths === []) {
            $widths = [(int) ($asset->width ?? 640)];
        }

        $base = $prefix.'/'.$asset->path;
        $variants = ['avif' => [], 'webp' => [], 'jpg' => []];
        foreach (['avif', 'webp', 'jpg'] as $ext) {
            foreach ($widths as $w) {
                $variants[$ext][] = "{$base}-{$w}.{$ext} {$w}w";
            }
        }

        return [$base.'-'.max($widths).'.jpg', $variants];
    }

    private function iso(mixed $date): ?string
    {
        return $date instanceof DateTimeInterface ? $date->format(DATE_ATOM) : null;
    }
}
