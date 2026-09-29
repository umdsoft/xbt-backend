<?php

declare(strict_types=1);

namespace Tests\Feature\Advisor\Outreach\Pipeline;

use App\Domains\Advisor\Outreach\Services\Pipeline\HostResolver;
use App\Domains\Advisor\Outreach\Services\Pipeline\WebsiteReader;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/** Spec 2026-09-29 §5: safe, small, text-only reads of a company's own site. */
class WebsiteReaderTest extends TestCase
{
    private function resolveTo(string $ip): void
    {
        $this->app->instance(HostResolver::class, new class($ip) extends HostResolver
        {
            public function __construct(private readonly string $ip) {}

            public function resolve(string $host): array
            {
                return [$this->ip];
            }
        });
    }

    private function html(string $body): string
    {
        return '<html><head><style>.x{}</style><script>var secret=1;</script></head><body><nav>Menu Home</nav>'.$body.'<footer>© Acme</footer></body></html>';
    }

    public function test_reads_home_and_about_text_without_scripts(): void
    {
        $this->resolveTo('93.184.216.34');
        $long = str_repeat('Acme builds payment apps for banks in the Baltics. ', 6);
        Http::fake([
            'https://acme.test/' => Http::response($this->html('<p>'.$long.'</p><a href="/about-us">About</a>'), 200, ['Content-Type' => 'text/html; charset=utf-8']),
            'https://acme.test/about-us' => Http::response($this->html('<p>Founded in 2011, offices in Riga and Vilnius.</p>'), 200, ['Content-Type' => 'text/html']),
        ]);

        $page = app(WebsiteReader::class)->read('acme.test');

        $this->assertSame('https://acme.test/', $page['url']);
        $this->assertStringContainsString('Acme builds payment apps', $page['text']);
        $this->assertStringContainsString('Founded in 2011', $page['text']);
        $this->assertStringNotContainsString('secret', $page['text']);
        $this->assertStringNotContainsString('Menu Home', $page['text']);
    }

    public function test_private_addresses_are_never_fetched(): void
    {
        $this->resolveTo('10.0.0.5');
        Http::fake();

        $this->assertNull(app(WebsiteReader::class)->read('acme.test'));
        Http::assertNothingSent();
        $this->assertFalse(WebsiteReader::isPublic('127.0.0.1'));
        $this->assertFalse(WebsiteReader::isPublic('100.64.1.1'));
        $this->assertFalse(WebsiteReader::isPublic('fd00::1'));
        $this->assertTrue(WebsiteReader::isPublic('93.184.216.34'));
    }

    public function test_redirects_stay_on_the_same_site(): void
    {
        $this->resolveTo('93.184.216.34');
        Http::fake([
            'https://acme.test/' => Http::response('', 301, ['Location' => 'https://evil.example/']),
            'https://www.acme.test/' => Http::response('', 302, ['Location' => '/en/']),
            'https://www.acme.test/en/' => Http::response($this->html('<p>'.str_repeat('Acme makes logistics software for ports. ', 8).'</p>'), 200, ['Content-Type' => 'text/html']),
        ]);

        $page = app(WebsiteReader::class)->read('acme.test');

        $this->assertSame('https://www.acme.test/en/', $page['url']);
        Http::assertNotSent(fn ($r) => str_contains($r->url(), 'evil.example'));
    }

    public function test_unusable_sites_give_null(): void
    {
        $this->resolveTo('93.184.216.34');
        Http::fake([
            'https://pdf.test/*' => Http::response('%PDF', 200, ['Content-Type' => 'application/pdf']),
            'https://www.pdf.test/*' => Http::response('', 404),
            'https://thin.test/*' => Http::response($this->html('<p>Hi</p>'), 200, ['Content-Type' => 'text/html']),
            'https://www.thin.test/*' => Http::response('', 404),
        ]);

        $this->assertNull(app(WebsiteReader::class)->read('pdf.test'));
        $this->assertNull(app(WebsiteReader::class)->read('thin.test'));
        $this->assertNull(app(WebsiteReader::class)->read('not a domain'));
    }
}
