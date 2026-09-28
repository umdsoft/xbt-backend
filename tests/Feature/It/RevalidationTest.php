<?php

declare(strict_types=1);

namespace Tests\Feature\It;

use App\Domains\It\Jobs\PingFrontendRevalidate;
use App\Domains\It\Models\Setting;
use App\Domains\It\Services\FrontendRevalidator;
use App\Domains\It\Support\ContentStatus;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;

/** Backend -> Nuxt revalidation webhook (debounced, queued, secret header). */
final class RevalidationTest extends ItTestCase
{
    private const URL = 'https://it.example.test/_srv/revalidate';

    protected function setUp(): void
    {
        parent::setUp();
        config(['it.revalidate.url' => self::URL, 'it.revalidate.secret' => 'test-revalidate-secret']);
    }

    public function test_publishing_pings_nuxt_with_tags_and_secret(): void
    {
        Http::fake([self::URL => Http::response(null, 204)]);

        $page = $this->makePage(['slug' => 't-reval-page']);

        Http::assertSent(fn (HttpRequest $r): bool => $r->url() === self::URL
            && $r->method() === 'POST'
            && $r->header('X-Revalidate-Secret') === ['test-revalidate-secret']
            && $r['tags'] === ['page:t-reval-page']);
        $this->assertSame('t-reval-page', $page->slug);
    }

    public function test_writes_are_debounced_into_one_job(): void
    {
        Queue::fake();

        $page = $this->makePage();
        $this->makeSection($page, ['key' => 'a']);
        $this->makeSection($page, ['key' => 'b']);
        $this->makeFact();

        Queue::assertPushed(PingFrontendRevalidate::class, 1);

        $pending = cache()->get(FrontendRevalidator::PENDING);
        $this->assertContains('page:'.$page->slug, $pending);
        $this->assertContains('facts', $pending);
    }

    public function test_draft_changes_do_not_ping(): void
    {
        Queue::fake();

        $this->makePage(['status' => ContentStatus::DRAFT]);

        Queue::assertNothingPushed();
    }

    public function test_unpublish_pings(): void
    {
        Queue::fake();
        $page = $this->makePage();
        app(FrontendRevalidator::class)->takePending();
        Queue::fake();

        $page->update(['status' => ContentStatus::DRAFT]);

        Queue::assertPushed(PingFrontendRevalidate::class, 1);
    }

    public function test_wildcard_sends_all(): void
    {
        Http::fake([self::URL => Http::response(null, 204)]);

        Setting::put(Setting::CONTACT_EMAIL, 'a@b.test');
        app(FrontendRevalidator::class)->queue(['*']);

        Http::assertSent(fn (HttpRequest $r): bool => $r->url() === self::URL && $r->data() === ['all' => true]);
    }

    public function test_no_op_without_url(): void
    {
        config(['it.revalidate.url' => null]);
        Queue::fake();
        Http::fake();

        $this->makePage();

        Queue::assertNothingPushed();
        Http::assertNothingSent();
    }

    public function test_failed_ping_keeps_tags_for_retry(): void
    {
        Http::fake([self::URL => Http::response('down', 503)]);
        app(FrontendRevalidator::class)->takePending();
        cache()->put(FrontendRevalidator::PENDING, ['page:x'], 60);

        try {
            (new PingFrontendRevalidate)->handle(app(FrontendRevalidator::class));
            $this->fail('A failed ping must throw so the queue retries it.');
        } catch (\RuntimeException) {
            // expected
        }

        $this->assertSame(['page:x'], cache()->get(FrontendRevalidator::PENDING));
    }
}
