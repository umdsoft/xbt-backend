<?php

declare(strict_types=1);

namespace Tests\Feature\It;

use App\Domains\It\Models\Event;
use App\Domains\It\Models\Faq;
use App\Domains\It\Models\MediaAsset;
use App\Domains\It\Models\NewsPost;
use App\Domains\It\Models\Resident;
use App\Domains\It\Models\Setting;
use App\Domains\It\Support\ContentStatus;
use Illuminate\Support\Str;

/**
 * Public read API (API-CONTRACT.md "Reads"): published-only, locale fallback
 * + locale_complete, filters, 404, ETag/Cache-Control, versioned cache.
 */
final class PublicApiTest extends ItTestCase
{
    public function test_facts_list_only_published_and_never_unverified(): void
    {
        $published = $this->makeFact();
        $unverified = $this->makeFact(['status' => ContentStatus::UNVERIFIED]);
        $draft = $this->makeFact(['status' => ContentStatus::DRAFT]);

        $keys = collect($this->getJson('/api/it/public/facts')->assertOk()->json())->pluck('key');

        $this->assertContains($published->id, $keys);
        $this->assertNotContains($unverified->id, $keys);
        $this->assertNotContains($draft->id, $keys);
    }

    public function test_fact_shape_has_parsed_counter_parts(): void
    {
        $fact = $this->makeFact(['value' => ['en' => '$4.3B', 'ru' => '$4.3B', 'uz' => '$4.3B']]);

        $item = collect($this->getJson('/api/it/public/facts')->json())->firstWhere('key', $fact->id);

        $this->assertSame('$4.3B', $item['value']);
        $this->assertSame(4.3, $item['number']);
        $this->assertSame('$', $item['prefix']);
        $this->assertSame('B', $item['suffix']);
        $this->assertSame('test source', $item['source']);
        $this->assertSame('khorezm', $item['scope']);
        $this->assertArrayHasKey('valid_as_of', $item);
        $this->assertArrayHasKey('source_url', $item);
    }

    public function test_locale_fallback_and_locale_complete(): void
    {
        $fact = $this->makeFact(['label' => ['en' => 'Residents', 'ru' => 'Резиденты', 'uz' => null]]);

        $ru = collect($this->getJson('/api/it/public/facts?locale=ru')->json())->firstWhere('key', $fact->id);
        $uz = collect($this->getJson('/api/it/public/facts?locale=uz')->json())->firstWhere('key', $fact->id);
        $bad = collect($this->getJson('/api/it/public/facts?locale=xx')->json())->firstWhere('key', $fact->id);

        $this->assertSame('Резиденты', $ru['label']);
        $this->assertTrue($ru['locale_complete']);
        $this->assertSame('Residents', $uz['label'], 'uz falls back to en');
        $this->assertFalse($uz['locale_complete']);
        $this->assertSame('Residents', $bad['label'], 'unknown locale resolves to en');
    }

    public function test_page_returns_published_sections_with_resolved_facts(): void
    {
        $fact = $this->makeFact();
        $hidden = $this->makeFact(['status' => ContentStatus::UNVERIFIED]);
        $page = $this->makePage();
        $this->makeSection($page, [
            'key' => 'numbers', 'type' => 'stats', 'sort' => 20,
            'body' => ['en' => 'We have {{fact:'.$fact->id.'|label}} companies.', 'ru' => 'У нас {{fact:'.$fact->id.'}}.', 'uz' => 'Bizda {{fact:'.$fact->id.'}}.'],
            'data' => ['items' => [
                ['fact' => $fact->id, 'caption' => ['en' => 'Companies', 'ru' => 'Компании', 'uz' => 'Kompaniyalar']],
                ['fact' => $hidden->id],
            ]],
        ]);
        $this->makeSection($page, ['key' => 'hero', 'sort' => 10]);
        $this->makeSection($page, ['key' => 'draft', 'sort' => 30, 'status' => ContentStatus::DRAFT]);

        $json = $this->getJson('/api/it/public/pages/'.$page->slug.'?locale=ru')->assertOk()->json();

        $this->assertSame($page->slug, $json['page']['slug']);
        $this->assertSame('Тестовая страница', $json['page']['title']);
        $this->assertTrue($json['page']['locale_complete']);
        $this->assertSame(['hero', 'numbers'], array_column($json['sections'], 'key'), 'ordered, drafts excluded');

        $numbers = $json['sections'][1];
        $this->assertSame('stats', $numbers['type']);
        $this->assertSame('Компании', $numbers['data']['items'][0]['caption']);
        $this->assertSame([$fact->id], array_column($numbers['facts'], 'key'), 'unverified facts are never returned');
        $this->assertTrue($numbers['locale_complete']);
    }

    public function test_section_data_fallback_marks_incomplete(): void
    {
        $page = $this->makePage();
        $this->makeSection($page, ['data' => ['aside' => ['en' => 'Only English']]]);

        $section = $this->getJson('/api/it/public/pages/'.$page->slug.'?locale=uz')->json('sections.0');

        $this->assertSame('Only English', $section['data']['aside']);
        $this->assertFalse($section['locale_complete']);
    }

    public function test_unknown_or_draft_page_is_404(): void
    {
        $draft = $this->makePage(['status' => ContentStatus::DRAFT]);

        $this->getJson('/api/it/public/pages/does-not-exist-'.Str::lower(Str::random(6)))
            ->assertNotFound()->assertJsonStructure(['message']);
        $this->getJson('/api/it/public/pages/'.$draft->slug)->assertNotFound();
    }

    public function test_etag_and_cache_control(): void
    {
        $this->makeFact();

        $first = $this->getJson('/api/it/public/facts')->assertOk();
        $etag = $first->headers->get('ETag');
        $cacheControl = (string) $first->headers->get('Cache-Control');

        $this->assertNotEmpty($etag);
        $this->assertStringContainsString('public', $cacheControl);
        $this->assertStringContainsString('max-age=60', $cacheControl);

        $this->getJson('/api/it/public/facts', ['If-None-Match' => $etag])->assertStatus(304);
    }

    public function test_cms_write_bumps_cache_version(): void
    {
        $fact = $this->makeFact(['label' => ['en' => 'Before', 'ru' => 'Before', 'uz' => 'Before']]);
        $this->assertSame('Before', collect($this->getJson('/api/it/public/facts')->json())->firstWhere('key', $fact->id)['label']);

        $fact->label = ['en' => 'After', 'ru' => 'After', 'uz' => 'After'];
        $fact->save();

        $this->assertSame('After', collect($this->getJson('/api/it/public/facts')->json())->firstWhere('key', $fact->id)['label']);
    }

    public function test_public_api_is_stateless(): void
    {
        $response = $this->getJson('/api/it/public/facts', ['Origin' => 'http://localhost:5173', 'Referer' => 'http://localhost:5173/']);

        $response->assertOk();
        $this->assertEmpty($response->headers->getCookies(), 'no session cookie');
    }

    public function test_residents_filters_and_facets(): void
    {
        $tag = Str::lower(Str::random(6));
        $big = Resident::query()->create([
            'slug' => 't-big-'.$tag, 'name' => 'Big '.$tag, 'sector' => 'sector-'.$tag, 'employees_count' => 120,
            'export_markets' => ['de', 'US'], 'description' => ['en' => 'Big one'], 'status' => ContentStatus::PUBLISHED,
        ]);
        Resident::query()->create([
            'slug' => 't-small-'.$tag, 'name' => 'Small '.$tag, 'sector' => 'other-'.$tag, 'employees_count' => 5,
            'export_markets' => ['KZ'], 'status' => ContentStatus::PUBLISHED,
        ]);
        Resident::query()->create([
            'slug' => 't-draft-'.$tag, 'name' => 'Draft '.$tag, 'sector' => 'sector-'.$tag, 'status' => ContentStatus::DRAFT,
        ]);

        $this->assertSame('51-200', $big->refresh()->size_bucket);
        $this->assertSame(['DE', 'US'], $big->export_markets);

        $bySector = $this->getJson('/api/it/public/residents?sector=sector-'.$tag)->assertOk()->json();
        $this->assertSame([$big->slug], array_column($bySector['data'], 'slug'));
        $this->assertContains(['value' => 'sector-'.$tag, 'count' => 1], $bySector['facets']['sector']);

        $bySize = collect($this->getJson('/api/it/public/residents?size=1-10')->json('data'))->pluck('slug');
        $this->assertContains('t-small-'.$tag, $bySize);
        $this->assertNotContains($big->slug, $bySize);

        $byMarket = collect($this->getJson('/api/it/public/residents?market=us')->json('data'))->pluck('slug');
        $this->assertContains($big->slug, $byMarket);

        $item = collect($bySector['data'])->first();
        $this->assertSame(['id', 'slug', 'name', 'sector', 'sub_sector', 'employees_count', 'size_bucket', 'export_markets',
            'description', 'website', 'district', 'resident_since', 'logo', 'locale_complete'], array_keys($item));
        $this->assertArrayNotHasKey('contact_email', $item);
    }

    public function test_empty_collection_shape(): void
    {
        $response = $this->getJson('/api/it/public/projects?sector=nothing-'.Str::random(8))->assertOk();

        $this->assertSame([], $response->json('data'));
        $this->assertStringContainsString('"data":[]', $response->getContent());
    }

    public function test_events_upcoming_past_and_detail(): void
    {
        $tag = Str::lower(Str::random(6));
        $upcoming = Event::query()->create([
            'slug' => 't-up-'.$tag, 'title' => ['en' => 'Upcoming'], 'type' => 'forum',
            'starts_at' => now()->addWeek(), 'status' => ContentStatus::PUBLISHED,
        ]);
        $past = Event::query()->create([
            'slug' => 't-past-'.$tag, 'title' => ['en' => 'Past'], 'type' => 'delegation',
            'starts_at' => now()->subWeek(), 'status' => ContentStatus::PUBLISHED,
        ]);

        $up = collect($this->getJson('/api/it/public/events?when=upcoming')->json('data'))->pluck('slug');
        $gone = collect($this->getJson('/api/it/public/events?when=past')->json('data'))->pluck('slug');

        $this->assertContains($upcoming->slug, $up);
        $this->assertNotContains($past->slug, $up);
        $this->assertContains($past->slug, $gone);

        $detail = $this->getJson('/api/it/public/events/'.$upcoming->slug)->assertOk()->json();
        $this->assertSame('Upcoming', $detail['title']);
        $this->assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}[+-]\d{2}:\d{2}$/', $detail['starts_at']);
        $this->assertSame([], $detail['gallery']);

        $this->getJson('/api/it/public/events/t-missing-'.$tag)->assertNotFound();
    }

    public function test_event_gallery_keeps_order_and_hides_unpublished_media(): void
    {
        $make = fn (string $status): MediaAsset => MediaAsset::query()->forceCreate([
            'disk' => MediaAsset::DISK_STATIC, 'path' => 'g-'.Str::random(5), 'width' => 640, 'author' => 'A',
            'license' => 'client', 'status' => $status,
        ]);
        [$a, $b, $hidden] = [$make(ContentStatus::PUBLISHED), $make(ContentStatus::PUBLISHED), $make(ContentStatus::DRAFT)];
        $event = Event::query()->create([
            'slug' => 't-gal-'.Str::lower(Str::random(6)), 'title' => ['en' => 'G'], 'starts_at' => now()->addDay(),
            'gallery' => [$b->id, $hidden->id, $a->id], 'status' => ContentStatus::PUBLISHED,
        ]);

        $item = collect($this->getJson('/api/it/public/events')->json('data'))->firstWhere('slug', $event->slug);

        $this->assertSame([$b->id, $a->id], array_column($item['gallery'], 'id'));
        $this->assertSame([$b->id, $a->id], array_column($this->getJson('/api/it/public/events/'.$event->slug)->json('gallery'), 'id'));
    }

    public function test_news_pagination_hides_scheduled_posts(): void
    {
        $tag = Str::lower(Str::random(6));
        $live = NewsPost::query()->create([
            'slug' => 't-live-'.$tag, 'title' => ['en' => 'Live'], 'excerpt' => ['en' => 'Excerpt'],
            'body' => ['en' => 'Body'], 'published_at' => now()->subHour(), 'status' => ContentStatus::PUBLISHED,
        ]);
        $scheduled = NewsPost::query()->create([
            'slug' => 't-later-'.$tag, 'title' => ['en' => 'Later'], 'published_at' => now()->addDay(),
            'status' => ContentStatus::PUBLISHED,
        ]);

        $list = $this->getJson('/api/it/public/news')->assertOk()->json();
        $slugs = array_column($list['data'], 'slug');

        $this->assertContains($live->slug, $slugs);
        $this->assertNotContains($scheduled->slug, $slugs);
        $this->assertSame(1, $list['meta']['page']);
        $this->assertArrayHasKey('last_page', $list['meta']);
        $this->assertArrayHasKey('total', $list['meta']);
        $this->assertArrayNotHasKey('body', $list['data'][0]);

        $this->getJson('/api/it/public/news/'.$live->slug)->assertOk()->assertJsonPath('body', 'Body');
        $this->getJson('/api/it/public/news/'.$scheduled->slug)->assertNotFound();
    }

    public function test_faq_category_filter(): void
    {
        $tag = Str::lower(Str::random(6));
        Faq::query()->create(['key' => 't-a-'.$tag, 'category' => 'cat-'.$tag, 'question' => ['en' => 'Q1'], 'answer' => ['en' => 'A1'], 'sort' => 1, 'status' => ContentStatus::PUBLISHED]);
        Faq::query()->create(['key' => 't-b-'.$tag, 'category' => 'other-'.$tag, 'question' => ['en' => 'Q2'], 'answer' => ['en' => 'A2'], 'sort' => 2, 'status' => ContentStatus::PUBLISHED]);

        $data = $this->getJson('/api/it/public/faq?category=cat-'.$tag)->assertOk()->json('data');

        $this->assertSame(['Q1'], array_column($data, 'question'));
        $this->assertSame(['id', 'key', 'question', 'answer', 'category', 'sort', 'locale_complete'], array_keys($data[0]));
        $this->assertSame('t-a-'.$tag, $data[0]['key']);
    }

    public function test_credits_list_published_media_with_licence_data(): void
    {
        $asset = MediaAsset::query()->forceCreate([
            'key' => 't-img-'.Str::lower(Str::random(6)), 'disk' => MediaAsset::DISK_STATIC, 'path' => 'kalta-minor',
            'width' => 1920, 'height' => 1280, 'alt' => ['en' => 'Kalta Minor'], 'author' => 'A. Author',
            'license' => 'CC BY-SA 4.0', 'license_url' => 'https://creativecommons.org/licenses/by-sa/4.0/',
            'source_url' => 'https://commons.wikimedia.org/wiki/File:X.jpg', 'status' => ContentStatus::PUBLISHED,
            'modifications' => 'cropped, resized and re-encoded', 'attribution' => 'Bodleian Libraries',
            'place' => 'Kalta Minor, Itchan Kala, Khiva',
        ]);

        $item = collect($this->getJson('/api/it/public/credits')->assertOk()->json('data'))->firstWhere('id', $asset->id);

        $this->assertSame('/img/kalta-minor-1920.jpg', $item['url']);
        $this->assertContains('/img/kalta-minor-640.avif 640w', $item['variants']['avif']);
        $this->assertSame('A. Author', $item['author']);
        $this->assertSame('CC BY-SA 4.0', $item['license']);
        $this->assertSame('cropped, resized and re-encoded', $item['modifications'], 'CC BY-SA: changes are indicated');
        $this->assertSame('Bodleian Libraries', $item['attribution']);
        $this->assertSame('Kalta Minor, Itchan Kala, Khiva', $item['place']);
        $this->assertContains('/img/kalta-minor-960.webp 960w', $item['variants']['webp']);
        $this->assertContains('/img/kalta-minor-1920.jpg 1920w', $item['variants']['jpg']);
    }

    public function test_site_settings(): void
    {
        Setting::put(Setting::CONTACT_EMAIL, 'invest@example.test');
        Setting::put(Setting::CONTACT_ADDRESS, ['en' => 'Urgench', 'ru' => 'Ургенч', 'uz' => null]);
        Setting::put(Setting::SHOW_PDF_DOWNLOADS, true);
        Setting::put(Setting::SOCIAL, [['network' => 'linkedin', 'url' => 'https://linkedin.com/x'], ['network' => '']]);

        $json = $this->getJson('/api/it/public/site?locale=uz')->assertOk()->json();

        $this->assertSame('invest@example.test', $json['contact']['email']);
        $this->assertSame('Urgench', $json['contact']['address']);
        $this->assertFalse($json['locale_complete']);
        $this->assertTrue($json['flags']['show_pdf_downloads']);
        $this->assertFalse($json['flags']['forward_leads_enabled']);
        $this->assertSame([['network' => 'linkedin', 'url' => 'https://linkedin.com/x']], $json['social']);
        $this->assertNotNull($json['updated_at']);
    }

    public function test_reads_are_throttled(): void
    {
        config(['it.public.per_minute' => 2]);

        $this->getJson('/api/it/public/faq')->assertOk();
        $this->getJson('/api/it/public/faq')->assertOk();
        $this->getJson('/api/it/public/faq')->assertStatus(429)->assertHeader('Retry-After');
    }
}
