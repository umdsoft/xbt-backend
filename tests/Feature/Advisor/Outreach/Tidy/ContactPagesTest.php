<?php

declare(strict_types=1);

namespace Tests\Feature\Advisor\Outreach\Tidy;

use App\Domains\Advisor\Outreach\Services\Pipeline\HostResolver;
use App\Domains\Advisor\Outreach\Services\Pipeline\PageStatus;
use App\Domains\Advisor\Outreach\Services\Pipeline\SiteRead;
use App\Domains\Advisor\Outreach\Services\Pipeline\SiteUnreachable;
use App\Domains\Advisor\Outreach\Services\Pipeline\WebsiteReader;
use GuzzleHttp\Exception\RequestException as TransferFailed;
use GuzzleHttp\Promise\Create;
use GuzzleHttp\Promise\PromiseInterface;
use GuzzleHttp\Psr7\Response as PsrResponse;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Psr\Http\Message\RequestInterface;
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

    private function read(string $domain = 'acme.test'): SiteRead
    {
        return app(WebsiteReader::class)->contactPages($domain);
    }

    /** @return array<int, string> the URLs read */
    private function urls(string $domain = 'acme.test'): array
    {
        return array_column($this->read($domain)->pages, 'url');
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

    public function test_links_of_other_schemes_never_take_a_contact_place(): void
    {
        $this->resolveTo('93.184.216.34');
        Http::fake([
            'https://acme.test/' => $this->page('<a href="skype:acme?call">Contact</a><a href="viber://chat?number=1">Contact</a>'
                .'<a href="whatsapp://send">Contact</a><a href="ftp://acme.test/contact">Contact</a><a href="/contact">Contact</a><a href="/impressum">Legal</a>'),
            '*' => $this->page('<p>page</p>'),
        ]);

        $this->assertSame(['https://acme.test/', 'https://acme.test/contact', 'https://acme.test/impressum'], $this->urls());
    }

    public function test_a_readable_home_page_is_ok_and_its_raw_html_is_kept(): void
    {
        $this->resolveTo('93.184.216.34');
        $home = '<html><body><script>var mail="info@acme.test";</script><p>'.str_repeat('Acme builds payment apps. ', 12).'</p></body></html>';
        Http::fake(['https://acme.test/' => Http::response($home, 200, ['Content-Type' => 'text/html'])]);

        $read = $this->read();

        $this->assertSame(PageStatus::Ok, $read->status);
        $this->assertSame([['url' => 'https://acme.test/', 'html' => $home]], $read->pages);
    }

    public function test_a_home_page_with_little_text_is_thin_but_still_searched(): void
    {
        $this->resolveTo('93.184.216.34');
        $home = '<html><body><a href="mailto:info@acme.test"></a><div id="app"></div></body></html>';
        Http::fake(['https://acme.test/' => Http::response($home, 200, ['Content-Type' => 'text/html'])]);

        $read = $this->read();

        $this->assertSame(PageStatus::Thin, $read->status);
        $this->assertSame($home, $read->pages[0]['html']);
    }

    public function test_an_oversized_home_page_is_read_up_to_the_cap(): void
    {
        $this->resolveTo('93.184.216.34');
        $body = '<html><body><a href="mailto:info@acme.test">Mail</a><p>'.str_repeat('Acme builds payment apps. ', 12).'</p><!--'
            .str_repeat('x', WebsiteReader::MAX_BYTES).'--><p>LATE</p></body></html>';
        Http::fake(['https://acme.test/' => Http::response($body, 200, ['Content-Type' => 'text/html', 'Content-Length' => (string) strlen($body)])]);

        $read = $this->read();

        $this->assertSame(PageStatus::TooLarge, $read->status);
        $this->assertSame(WebsiteReader::MAX_BYTES, strlen($read->pages[0]['html']));
        $this->assertStringContainsString('mailto:info@acme.test', $read->pages[0]['html']);
        $this->assertStringNotContainsString('LATE', $read->pages[0]['html']);
        // The pipeline's text read still refuses it: the cap is not weakened there.
        $this->assertNull(app(WebsiteReader::class)->read('acme.test'));
    }

    public function test_an_oversized_download_stops_at_the_cap_on_the_real_transport(): void
    {
        $this->resolveTo('93.184.216.34');
        $chunks = 0;
        $body = '<p>'.str_repeat('Acme builds payment apps. ', 12).'</p><!--'.str_repeat('x', 3_000_000).'-->';
        $curl = function (RequestInterface $request, array $options) use ($body, &$chunks): PromiseInterface {
            $response = new PsrResponse(200, ['Content-Type' => 'text/html', 'Content-Length' => (string) strlen($body)], $options['sink']);
            $options['on_headers']($response); // throws ResponseTooLarge if the declared size were refused
            foreach (str_split($body, 65536) as $chunk) {
                $chunks++;
                if ($options['sink']->write($chunk) !== strlen($chunk)) {
                    return Create::rejectionFor(new TransferFailed('cURL error 23', $request, $response, null, ['errno' => CURLE_WRITE_ERROR]));
                }
            }

            return Create::promiseFor($response);
        };

        $read = (new WebsiteReader(app(HostResolver::class), $curl))->contactPages('acme.test');

        $this->assertSame(PageStatus::TooLarge, $read->status);
        $this->assertSame((int) ceil(WebsiteReader::MAX_BYTES / 65536), $chunks, 'the download stops at 800 KB');
    }

    public function test_refusals_by_the_far_side_are_named(): void
    {
        $this->resolveTo('93.184.216.34');
        $cases = [
            401 => PageStatus::Blocked, 403 => PageStatus::Blocked, 429 => PageStatus::Blocked, 451 => PageStatus::Blocked,
            404 => PageStatus::NotFound, 410 => PageStatus::NotFound, 400 => PageStatus::Refused,
        ];
        // codeNNN.test answers HTTP NNN, on the apex and on www.
        Http::fake(fn (Request $r) => Http::response('', (int) preg_replace('~\D~', '', (string) parse_url($r->url(), PHP_URL_HOST))));
        foreach ($cases as $code => $status) {
            $read = $this->read('code'.$code.'.test');

            $this->assertSame($status, $read->status, (string) $code);
            $this->assertSame($code, $read->httpStatus, (string) $code);
            $this->assertSame([], $read->pages);
        }
    }

    public function test_a_page_that_is_not_html_is_named(): void
    {
        $this->resolveTo('93.184.216.34');
        Http::fake(['*' => Http::response('%PDF', 200, ['Content-Type' => 'application/pdf'])]);

        $this->assertSame(PageStatus::NotHtml, $this->read()->status);
    }

    public function test_a_home_page_that_moved_to_another_domain_names_the_new_host(): void
    {
        $this->resolveTo('93.184.216.34');
        Http::fake([
            'https://acme.test/' => Http::response('', 301, ['Location' => 'https://acme-group.example/en/']),
            'https://www.acme.test/' => Http::response('', 301, ['Location' => 'https://acme-group.example/']),
        ]);

        $read = $this->read();

        $this->assertSame(PageStatus::MovedOffSite, $read->status);
        $this->assertSame('acme-group.example', $read->movedTo);
        Http::assertNotSent(fn (Request $r): bool => str_contains($r->url(), 'acme-group.example'));
    }

    public function test_a_domain_that_does_not_resolve_is_no_dns_not_unreachable(): void
    {
        $this->resolveTo();
        Http::fake();

        $this->assertSame(PageStatus::NoDns, $this->read()->status);
        Http::assertNothingSent();
    }

    public function test_the_far_side_answering_on_either_start_wins_over_a_missing_www(): void
    {
        $this->app->instance(HostResolver::class, new class extends HostResolver
        {
            public function resolve(string $host): array
            {
                return str_starts_with($host, 'www.') ? [] : ['93.184.216.34'];
            }
        });
        Http::fake(['*' => Http::response('', 403)]);

        $this->assertSame(PageStatus::Blocked, $this->read()->status);
    }

    public function test_a_host_resolving_only_to_non_public_addresses_is_named_and_never_requested(): void
    {
        foreach ([['10.0.0.5'], ['0.0.0.0'], ['93.184.216.34', '127.0.0.1']] as $ips) {
            $this->resolveTo(...$ips);
            Http::fake();

            $read = $this->read();

            $this->assertSame(PageStatus::NonPublic, $read->status, implode(',', $ips));
            $this->assertFalse($read->answered(), 'our resolver answered, not the site');
        }
        Http::assertNothingSent();
    }

    public function test_an_invalid_domain_is_refused_without_any_request(): void
    {
        Http::fake();

        $read = $this->read('https://acme.test/');

        $this->assertSame(PageStatus::Refused, $read->status);
        $this->assertFalse($read->answered());
        Http::assertNothingSent();
    }

    public function test_answered_says_whether_the_sites_server_answered_us(): void
    {
        $this->resolveTo('93.184.216.34');
        Http::fake([
            'https://ok.test/' => $this->page('<p>'.str_repeat('Acme builds apps. ', 20).'</p>'),
            'https://loop.test/' => Http::response('', 302, ['Location' => 'https://loop.test/']),
            'https://www.loop.test/' => Http::response('', 302, ['Location' => 'https://www.loop.test/']),
            'https://moved.test/' => Http::response('', 301, ['Location' => 'https://elsewhere.example/']),
            'https://www.moved.test/' => Http::response('', 301, ['Location' => 'https://elsewhere.example/']),
            'https://port.test/' => Http::response('', 301, ['Location' => 'https://port.test:8443/']),
            'https://www.port.test/' => Http::response('', 301, ['Location' => 'https://www.port.test:8443/']),
            '*' => Http::response('', 403),
        ]);

        $this->assertTrue($this->read('ok.test')->answered());
        $this->assertTrue($this->read('blocked.test')->answered());
        $this->assertTrue($this->read('moved.test')->answered());
        $loop = $this->read('loop.test');
        $this->assertSame(PageStatus::Refused, $loop->status);
        $this->assertSame(302, $loop->httpStatus, 'a redirect loop is a refusal after an answer');
        $this->assertTrue($loop->answered());
        $port = $this->read('port.test');
        $this->assertSame([PageStatus::Refused, 301], [$port->status, $port->httpStatus]);
        $this->assertTrue($port->answered());
    }

    public function test_a_contact_page_that_fails_is_left_out(): void
    {
        $this->resolveTo('93.184.216.34');
        Http::fake([
            'https://acme.test/' => $this->page('<a href="/contact">Contact</a><a href="/impressum">Impressum</a>'),
            'https://acme.test/contact' => Http::failedConnection('cURL error 28: Operation timed out'),
            'https://acme.test/impressum' => Http::response('', 403),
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

    public function test_a_network_failure_on_both_starts_is_unreachable(): void
    {
        $this->resolveTo('93.184.216.34');
        Http::fake(['*' => Http::failedConnection('cURL error 7: Failed to connect')]);

        $this->expectException(SiteUnreachable::class);
        $this->read();
    }
}
