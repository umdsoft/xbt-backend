<?php

declare(strict_types=1);

namespace App\Domains\It\Http\Controllers\Public;

use App\Domains\It\Http\Presenters\PublicPresenter;
use App\Domains\It\Http\PublicResponder;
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
use App\Domains\It\Models\Setting;
use App\Domains\It\Models\Startup;
use App\Domains\It\Support\Locale;
use App\Domains\It\Support\LocalizedText;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;

/**
 * Public read API (`/api/it/public/*`, API-CONTRACT.md "Reads").
 * Stateless, throttled, cached; only `published` records are returned.
 */
final class PublicContentController
{
    public function __construct(private readonly PublicResponder $responder) {}

    public function site(Request $request): JsonResponse
    {
        $locale = $this->locale($request);

        return $this->responder->respond($request, 'site', ['locale' => $locale], function () use ($locale): array {
            $rows = Setting::query()->whereIn('key', Setting::KEYS)->get()->keyBy('key');
            $value = static fn (string $key) => $rows->get($key)?->value;

            $address = $value(Setting::CONTACT_ADDRESS);
            $social = collect(is_array($value(Setting::SOCIAL)) ? $value(Setting::SOCIAL) : [])
                ->filter(static fn ($item): bool => is_array($item) && filled($item['network'] ?? null) && filled($item['url'] ?? null))
                ->map(static fn (array $item): array => ['network' => (string) $item['network'], 'url' => (string) $item['url']])
                ->values()
                ->all();

            return [
                'contact' => [
                    'email' => $this->stringOrNull($value(Setting::CONTACT_EMAIL)),
                    'phone' => $this->stringOrNull($value(Setting::CONTACT_PHONE)),
                    'address' => LocalizedText::resolve($address, $locale),
                ],
                'flags' => [
                    'show_pdf_downloads' => (bool) $value(Setting::SHOW_PDF_DOWNLOADS),
                    'forward_leads_enabled' => (bool) config('it.crm.forward_leads'),
                ],
                'social' => $social,
                'updated_at' => $rows->pluck('updated_at')->filter()->max()?->format(DATE_ATOM),
                'locale_complete' => ! LocalizedText::fellBack($address, $locale),
            ];
        });
    }

    public function facts(Request $request): JsonResponse
    {
        $locale = $this->locale($request);

        return $this->responder->respond($request, 'facts', ['locale' => $locale], function () use ($locale): array {
            $presenter = new PublicPresenter($locale);

            return Fact::query()->published()->orderBy('sort')->orderBy('id')->get()
                ->map(fn (Fact $fact): array => $presenter->fact($fact))
                ->all();
        });
    }

    public function page(Request $request, string $slug): JsonResponse
    {
        $locale = $this->locale($request);

        return $this->responder->respond($request, 'page', ['locale' => $locale, 'slug' => $slug], function () use ($slug, $locale): ?array {
            $page = Page::query()->published()->where('slug', $slug)->first();
            if ($page === null) {
                return null;
            }

            $sections = Section::query()->published()->where('page_id', $page->id)
                ->orderBy('sort')->orderBy('id')->get();

            $factIds = $sections->flatMap(fn (Section $s): array => $s->referencedFactIds())->unique()->values()->all();
            $facts = $factIds === []
                ? collect()
                : Fact::query()->published()->whereIn('id', $factIds)->get()->keyBy('id');

            return (new PublicPresenter($locale))->page($page, $sections, $facts);
        });
    }

    public function residents(Request $request): JsonResponse
    {
        $filters = $this->filters($request, ['sector', 'size', 'market']);

        return $this->collection($request, 'residents', $filters, function (PublicPresenter $p) use ($filters): array {
            $all = Resident::query()->published()->with('logo')->orderBy('sort')->orderBy('name')->get();

            $rows = $all
                ->when($filters['sector'] !== null, fn (Collection $c) => $c->where('sector', $filters['sector']))
                ->when($filters['size'] !== null, fn (Collection $c) => $c->where('size_bucket', $filters['size']))
                ->when($filters['market'] !== null, fn (Collection $c) => $c->filter(
                    fn (Resident $r): bool => in_array(strtoupper((string) $filters['market']), $r->export_markets ?? [], true),
                ));

            return [
                $rows->map(fn (Resident $r): array => $p->resident($r)),
                $all->isEmpty() ? [] : [
                    'sector' => PublicPresenter::facetCounts($all, 'sector'),
                    'size' => PublicPresenter::facetCounts($all, 'size_bucket'),
                    'market' => PublicPresenter::facetCounts($all, 'export_markets'),
                ],
            ];
        });
    }

    public function partners(Request $request): JsonResponse
    {
        $filters = $this->filters($request, ['type']);

        return $this->collection($request, 'partners', $filters, function (PublicPresenter $p) use ($filters): array {
            $all = Partner::query()->published()->with('logo')->orderBy('sort')->orderBy('id')->get();
            $rows = $all->when($filters['type'] !== null, fn (Collection $c) => $c->where('type', $filters['type']));

            return [
                $rows->map(fn (Partner $r): array => $p->partner($r)),
                $all->isEmpty() ? [] : ['type' => PublicPresenter::facetCounts($all, 'type')],
            ];
        });
    }

    public function education(Request $request): JsonResponse
    {
        $filters = $this->filters($request, ['type']);

        return $this->collection($request, 'education', $filters, function (PublicPresenter $p) use ($filters): array {
            $all = EducationCenter::query()->published()->with('logo')->orderBy('sort')->orderBy('id')->get();
            $rows = $all->when($filters['type'] !== null, fn (Collection $c) => $c->where('type', $filters['type']));

            return [
                $rows->map(fn (EducationCenter $r): array => $p->education($r)),
                $all->isEmpty() ? [] : ['type' => PublicPresenter::facetCounts($all, 'type')],
            ];
        });
    }

    public function startups(Request $request): JsonResponse
    {
        $filters = $this->filters($request, ['stage', 'sector', 'looking_for']);

        return $this->collection($request, 'startups', $filters, function (PublicPresenter $p) use ($filters): array {
            $all = Startup::query()->published()->with('logo')->orderBy('sort')->orderBy('name')->get();
            $rows = $all
                ->when($filters['stage'] !== null, fn (Collection $c) => $c->where('stage', $filters['stage']))
                ->when($filters['sector'] !== null, fn (Collection $c) => $c->where('sector', $filters['sector']))
                ->when($filters['looking_for'] !== null, fn (Collection $c) => $c->filter(
                    fn (Startup $s): bool => in_array($filters['looking_for'], $s->looking_for ?? [], true),
                ));

            return [
                $rows->map(fn (Startup $r): array => $p->startup($r)),
                $all->isEmpty() ? [] : [
                    'stage' => PublicPresenter::facetCounts($all, 'stage'),
                    'sector' => PublicPresenter::facetCounts($all, 'sector'),
                    'looking_for' => PublicPresenter::facetCounts($all, 'looking_for'),
                ],
            ];
        });
    }

    public function companies(Request $request): JsonResponse
    {
        $filters = $this->filters($request, ['sector']);

        return $this->collection($request, 'companies', $filters, function (PublicPresenter $p) use ($filters): array {
            $all = Company::query()->published()->with('logo')->orderBy('sort')->orderBy('name')->get();
            $rows = $all->when($filters['sector'] !== null, fn (Collection $c) => $c->where('sector', $filters['sector']));

            return [
                $rows->map(fn (Company $r): array => $p->company($r)),
                $all->isEmpty() ? [] : ['sector' => PublicPresenter::facetCounts($all, 'sector')],
            ];
        });
    }

    public function projects(Request $request): JsonResponse
    {
        $filters = $this->filters($request, ['sector', 'stage']);

        return $this->collection($request, 'projects', $filters, function (PublicPresenter $p) use ($filters): array {
            $all = Project::query()->published()->orderBy('sort')->orderBy('id')->get();
            $rows = $all
                ->when($filters['sector'] !== null, fn (Collection $c) => $c->where('sector', $filters['sector']))
                ->when($filters['stage'] !== null, fn (Collection $c) => $c->where('stage', $filters['stage']));

            return [
                $rows->map(fn (Project $r): array => $p->project($r)),
                $all->isEmpty() ? [] : [
                    'sector' => PublicPresenter::facetCounts($all, 'sector'),
                    'stage' => PublicPresenter::facetCounts($all, 'stage'),
                ],
            ];
        });
    }

    public function events(Request $request): JsonResponse
    {
        $filters = $this->filters($request, ['when']);
        $when = in_array($filters['when'], ['upcoming', 'past'], true) ? $filters['when'] : null;
        $filters['when'] = $when;
        // Upcoming/past depends on "now": bucket the cache key per minute.
        $filters['minute'] = $when === null ? null : now()->format('Y-m-d H:i');

        return $this->collection($request, 'events', $filters, function (PublicPresenter $p) use ($when): array {
            $all = Event::query()->published()->with('cover')->orderBy('starts_at')->orderBy('id')->get();
            Event::preloadGalleries($all);
            $now = now();
            $isPast = static fn (Event $e): bool => ($e->ends_at ?? $e->starts_at)->lt($now);

            $rows = match ($when) {
                'upcoming' => $all->reject($isPast)->values(),
                'past' => $all->filter($isPast)->sortByDesc('starts_at')->values(),
                default => $all->sortByDesc('starts_at')->values(),
            };

            return [
                $rows->map(fn (Event $e): array => $p->event($e)),
                $all->isEmpty() ? [] : ['type' => PublicPresenter::facetCounts($all, 'type')],
            ];
        });
    }

    public function event(Request $request, string $slug): JsonResponse
    {
        $locale = $this->locale($request);

        return $this->responder->respond($request, 'event', ['locale' => $locale, 'slug' => $slug], function () use ($slug, $locale): ?array {
            $event = Event::query()->published()->with('cover')->where('slug', $slug)->first();

            return $event === null ? null : (new PublicPresenter($locale))->event($event);
        });
    }

    public function news(Request $request): JsonResponse
    {
        $locale = $this->locale($request);
        $page = max(1, (int) $request->query('page', '1'));
        $perPage = (int) config('it.public.news_per_page', 12);
        // Scheduled posts appear when their time comes: bucket the key per minute.
        $params = ['locale' => $locale, 'page' => $page, 'minute' => now()->format('Y-m-d H:i')];

        return $this->responder->respond($request, 'news', $params, function () use ($locale, $page, $perPage): array {
            $presenter = new PublicPresenter($locale);
            $paginator = NewsPost::query()->visible()->with('cover')
                ->orderByDesc('published_at')->orderByDesc('id')
                ->paginate($perPage, ['*'], 'page', $page);

            return [
                'data' => collect($paginator->items())->map(fn (NewsPost $n): array => $presenter->news($n))->all(),
                'facets' => (object) [],
                'meta' => [
                    'page' => $paginator->currentPage(),
                    'last_page' => $paginator->lastPage(),
                    'total' => $paginator->total(),
                ],
            ];
        });
    }

    public function newsPost(Request $request, string $slug): JsonResponse
    {
        $locale = $this->locale($request);
        $params = ['locale' => $locale, 'slug' => $slug, 'minute' => now()->format('Y-m-d H:i')];

        return $this->responder->respond($request, 'news-post', $params, function () use ($slug, $locale): ?array {
            $post = NewsPost::query()->visible()->with('cover')->where('slug', $slug)->first();

            return $post === null ? null : (new PublicPresenter($locale))->news($post, withBody: true);
        });
    }

    public function faq(Request $request): JsonResponse
    {
        $filters = $this->filters($request, ['category']);

        return $this->collection($request, 'faq', $filters, function (PublicPresenter $p) use ($filters): array {
            $all = Faq::query()->published()->orderBy('sort')->orderBy('id')->get();
            $rows = $all->when($filters['category'] !== null, fn (Collection $c) => $c->where('category', $filters['category']));

            return [
                $rows->map(fn (Faq $f): array => $p->faq($f)),
                $all->isEmpty() ? [] : ['category' => PublicPresenter::facetCounts($all, 'category')],
            ];
        });
    }

    public function credits(Request $request): JsonResponse
    {
        return $this->collection($request, 'credits', [], function (PublicPresenter $p): array {
            $assets = MediaAsset::query()->published()->orderBy('sort')->orderBy('id')->get();

            return [$assets->map(fn (MediaAsset $a) => $p->media($a))->filter(), []];
        });
    }

    /**
     * `{data: [...], facets: {...}}`; `$build` returns [rows, facets].
     *
     * @param  array<string, mixed>  $filters
     * @param  \Closure(PublicPresenter): array{0: Collection<int, mixed>, 1: array<string, mixed>}  $build
     */
    private function collection(Request $request, string $endpoint, array $filters, \Closure $build): JsonResponse
    {
        $locale = $this->locale($request);

        return $this->responder->respond($request, $endpoint, ['locale' => $locale] + $filters, function () use ($build, $locale): array {
            [$rows, $facets] = $build(new PublicPresenter($locale));

            return [
                'data' => array_values($rows->all()),
                'facets' => $facets === [] ? (object) [] : $facets,
            ];
        });
    }

    /**
     * Scalar query filters (arrays and over-long values are ignored).
     *
     * @param  list<string>  $names
     * @return array<string, ?string>
     */
    private function filters(Request $request, array $names): array
    {
        $out = [];
        foreach ($names as $name) {
            $value = $request->query($name);
            $out[$name] = is_string($value) && $value !== '' && mb_strlen($value) <= 100 ? $value : null;
        }

        return $out;
    }

    private function locale(Request $request): string
    {
        return Locale::resolve($request->query('locale'));
    }

    private function stringOrNull(mixed $value): ?string
    {
        return is_string($value) && trim($value) !== '' ? $value : null;
    }
}
