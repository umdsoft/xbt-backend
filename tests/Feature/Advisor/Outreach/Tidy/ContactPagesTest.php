<?php

declare(strict_types=1);

namespace Tests\Feature\Advisor\Outreach\Tidy;

use App\Domains\Advisor\Outreach\Services\Pipeline\HostResolver;
use App\Domains\Advisor\Outreach\Services\Pipeline\SiteUnreachable;
use App\Domains\Advisor\Outreach\Services\Pipeline\WebsiteReader;
use GuzzleHttp\Promise\PromiseInterface;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/** Brief 2026-09-30 §2: the home page and up to two contact pages, raw, under the same read rules. */
class ContactPagesTest extends TestCase
{
    private function resolveTo(string ...$ips): void
    {
        $this->app->instance(HostResolver::class, new class($ips) extends HostResolver
        {
            /** @param  array<int, string>  $ips */
            public function __construct(private readonly array $ips) {}

            public function resolve(string $host): array
            {
                return $this->ips;
            }
        });
    }

    private function page(string $body): PromiseInterface
    {
        return Http::response('<html><body>'.$body.'</body></html>', 200, ['Content-Type' => 'text/html']);
    }

    /** @return array<int, string>|null the URLs read */
    private function urls(string $domain = 'acme.test'): ?array
    {
        $pages = app(WebsiteReader::class)->contactPages($domain);

        return $pages === null ? null : array_column($pages, 'url');
    }

    public function test_contact_like_links_come_first_then_about_at_most_two(): void
    {
        $this->resolveTo('93.184.216.34');
        Http::fake([
            'https://acme.test/' => $this->page(
                '<a href="/about-us">About</a><a href="https://other.example/contact">Partner</a>'
                .'<a href="/en/contact-us#form">Write</a><a href="/impressum">Legal</a><a href="/kontakt">DE</a>',
            ),
            '*' => $this->page('<p>page</p>'),
        ]);

        $this->assertSame(['https://acme.test/', 'https://acme.test/en/contact-us', 'https://acme.test/impressum'], $this->urls());
        Http::assertNotSent(fn (Request $r): bool => str_contains($r->url(), 'other.example') || str_contains($r->url(), 'about') || str_contains($r->url(), 'kontakt'));
    }

    public function test_link_text_counts_too_and_about_fills_the_second_place(): void
    {
        $this->resolveTo('93.184.216.34');
        Http::fake([
            'https://acme.test/' => $this->page('<a href="/o-nas"><span>About</span> us</a><a href="/page?id=7">İletişim</a><a href="/blog">Blog</a>'),
            '*' => $this->page('<p>page</p>'),
        ]);

        $this->assertSame(['https://acme.test/', 'https://acme.test/page?id=7', 'https://acme.test/o-nas'], $this->urls());
    }

    public function test_a_percent_encoded_path_and_a_subdomain_link_are_read(): void
    {
        $this->resolveTo('93.184.216.34');
        Http::fake([
            'https://acme.test/' => $this->page('<a href="/tr/ileti%C5%9Fim">Bize yazın</a><a href="https://www.acme.test/contacts/">Offices</a>'),
            '*' => $this->page('<p>page</p>'),
        ]);

        $this->assertSame(['https://acme.test/', 'https://acme.test/tr/ileti%C5%9Fim', 'https://www.acme.test/contacts/'], $this->urls());
    }

    public function test_mail_phone_and_script_links_and_the_home_page_are_not_contact_pages(): void
    {
        $this->resolveTo('93.184.216.34');
        Http::fake([
            'https://acme.test/' => $this->page('<a href="mailto:contact@acme.test">Contact</a><a href="tel:+100">Contact</a><a href="javascript:void(0)">Contact</a><a href="/">Contact</a>'),
            '*' => $this->page('<p>page</p>'),
        ]);

        $this->assertSame(['https://acme.test/'], $this->urls());
        Http::assertSentCount(1);
    }

    public function test_the_raw_html_is_kept_and_a_page_without_text_still_counts(): void
    {
        $this->resolveTo('93.184.216.34');
        $home = '<html><body><script>var mail="info@acme.test";</script><a href="mailto:info@acme.test"></a></body></html>';
        Http::fake(['https://acme.test/' => Http::response($home, 200, ['Content-Type' => 'text/html'])]);

        $pages = app(WebsiteReader::class)->contactPages('acme.test');

        $this->assertSame([['url' => 'https://acme.test/', 'html' => $home]], $pages);
    }

    public function test_a_contact_page_that_fails_is_left_out(): void
    {
        $this->resolveTo('93.184.216.34');
        Http::fake([
            'https://acme.test/' => $this->page('<a href="/contact">Contact</a><a href="/impressum">Impressum</a>'),
            'https://acme.test/contact' => Http::failedConnection('cURL error 28: Operation timed out'),
            'https://acme.test/impressum' => Http::response('', 503),
        ]);

        $this->assertSame(['https://acme.test/'], $this->urls());
    }

    public function test_the_contact_pages_share_the_read_deadline(): void
    {
        $this->resolveTo('93.184.216.34');
        Http::fake(function (Request $request) {
            if ($request->url() === 'https://acme.test/') {
                $this->travel(31)->seconds();

                return $this->page('<a href="/contact">Contact</a>');
            }

            return $this->page('<p>page</p>');
        });

        $this->assertSame(['https://acme.test/'], $this->urls());
        Http::assertSentCount(1);
    }

    public function test_private_addresses_invalid_domains_and_dead_sites_give_null(): void
    {
        $this->resolveTo('10.0.0.5');
        Http::fake(['*' => Http::response('', 404)]);
        $this->assertNull($this->urls());
        Http::assertNothingSent();

        $this->assertNull($this->urls('https://acme.test/'));

        $this->resolveTo('93.184.216.34');
        $this->assertNull($this->urls()); // 404 on the apex and on www: the site has no page for us
    }

    public function test_a_network_failure_on_both_starts_is_unreachable(): void
    {
        $this->resolveTo('93.184.216.34');
        Http::fake(['*' => Http::failedConnection('cURL error 7: Failed to connect')]);

        $this->expectException(SiteUnreachable::class);
        app(WebsiteReader::class)->contactPages('acme.test');
    }
}
