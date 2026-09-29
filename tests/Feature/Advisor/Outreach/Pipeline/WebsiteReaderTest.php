<?php

declare(strict_types=1);

namespace Tests\Feature\Advisor\Outreach\Pipeline;

use App\Domains\Advisor\Outreach\Services\Pipeline\HostResolver;
use App\Domains\Advisor\Outreach\Services\Pipeline\SiteUnreachable;
use App\Domains\Advisor\Outreach\Services\Pipeline\WebsiteReader;
use Closure;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Exception\RequestException as TransferFailed;
use GuzzleHttp\Promise\Create;
use GuzzleHttp\Promise\PromiseInterface;
use GuzzleHttp\Psr7\Request as PsrRequest;
use GuzzleHttp\Psr7\Response as PsrResponse;
use GuzzleHttp\TransferStats;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Psr\Http\Message\RequestInterface;
use RuntimeException;
use Tests\TestCase;
use Throwable;

/** Spec 2026-09-29 §5: safe, small, text-only reads of a company's own site. */
class WebsiteReaderTest extends TestCase
{
    private const CHUNK = 65536;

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

    private function html(string $body): string
    {
        return '<html><head><style>.x{}</style><script>var secret=1;</script></head><body><nav>Menu Home</nav>'.$body.'<footer>© Acme</footer></body></html>';
    }

    private function longText(): string
    {
        return str_repeat('Acme builds payment apps for banks in the Baltics. ', 6);
    }

    /**
     * Stands in for cURL under WebsiteReader's transport: runs on_headers, writes
     * the body into the sink in 64 KB chunks, stops like cURL (error 23) on a
     * short write, and reports the connected IP through on_stats.
     */
    private function curlLike(string $body, array $headers, string $connectedIp, int &$chunks): Closure
    {
        return function (RequestInterface $request, array $options) use ($body, $headers, $connectedIp, &$chunks): PromiseInterface {
            $response = new PsrResponse(200, $headers, $options['sink']);
            $finish = function (?Throwable $error) use ($request, $response, $options, $connectedIp): PromiseInterface {
                $options['on_stats'](new TransferStats($request, $response, 0.1, null, ['primary_ip' => $connectedIp]));

                return $error === null ? Create::promiseFor($response)
                    : Create::rejectionFor(new TransferFailed($error->getMessage(), $request, $response, $error, ['errno' => CURLE_WRITE_ERROR]));
            };

            try {
                $options['on_headers']($response);
            } catch (Throwable $e) {
                return $finish($e);
            }
            foreach (str_split($body, self::CHUNK) as $chunk) {
                $chunks++;
                if ($options['sink']->write($chunk) !== strlen($chunk)) {
                    return $finish(new RuntimeException('cURL error 23: Failure writing output to destination'));
                }
            }

            return $finish(null);
        };
    }

    private function readerOver(Closure $curl): WebsiteReader
    {
        return new WebsiteReader(app(HostResolver::class), $curl);
    }

    public function test_reads_home_and_about_text_without_scripts(): void
    {
        $this->resolveTo('93.184.216.34');
        $long = $this->longText();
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
        $this->assertTrue(WebsiteReader::isPublic('2606:2800:220:1:248:1893:25c8:1946'));
    }

    public function test_multicast_nat64_and_documentation_addresses_are_not_public(): void
    {
        $this->assertFalse(WebsiteReader::isPublic('224.0.0.1'));
        $this->assertFalse(WebsiteReader::isPublic('239.255.255.250'));
        $this->assertFalse(WebsiteReader::isPublic('64:ff9b::a00:1'));
        $this->assertFalse(WebsiteReader::isPublic('64:ff9b:1::a00:1'));
        $this->assertFalse(WebsiteReader::isPublic('2001:db8::1'));
        $this->assertFalse(WebsiteReader::isPublic('ff02::1'));
        $this->assertFalse(WebsiteReader::isPublic('::a00:5'));
        $this->assertFalse(WebsiteReader::isPublic('not an ip'));
    }

    public function test_a_mixed_dns_answer_is_refused(): void
    {
        $this->resolveTo('93.184.216.34', '10.0.0.5');
        Http::fake();

        $this->assertNull(app(WebsiteReader::class)->read('acme.test'));
        Http::assertNothingSent();
    }

    public function test_a_fetch_pins_the_checked_ip_without_proxy_or_client_redirects(): void
    {
        $this->resolveTo('93.184.216.34');
        $seen = [];
        Http::fake(function (Request $request, array $options) use (&$seen) {
            $seen[] = $options;

            return Http::response($this->html('<p>'.$this->longText().'</p>'), 200, ['Content-Type' => 'text/html']);
        });

        $this->assertNotNull(app(WebsiteReader::class)->read('acme.test'));

        $this->assertCount(1, $seen);
        $this->assertSame(['acme.test:443:93.184.216.34'], $seen[0]['curl'][CURLOPT_RESOLVE]);
        $this->assertFalse($seen[0]['allow_redirects']);
        $this->assertSame('', $seen[0]['proxy']);
        // A streamed request goes to Guzzle's stream handler, which ignores CURLOPT_RESOLVE.
        $this->assertEmpty($seen[0]['stream'] ?? null);
        $this->assertEquals(12, $seen[0]['timeout']);
        $this->assertEquals(6, $seen[0]['connect_timeout']);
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

    public function test_a_redirect_to_a_non_default_port_is_refused(): void
    {
        $this->resolveTo('93.184.216.34');
        Http::fake([
            'https://acme.test/' => Http::response('', 301, ['Location' => 'https://acme.test:80/']),
            'https://www.acme.test/' => Http::response('', 301, ['Location' => 'http://www.acme.test:443/']),
            '*' => Http::response($this->html('<p>'.$this->longText().'</p>'), 200, ['Content-Type' => 'text/html']),
        ]);

        $this->assertNull(app(WebsiteReader::class)->read('acme.test'));
        Http::assertNotSent(fn (Request $r) => str_contains($r->url(), ':80') || str_contains($r->url(), ':443'));
        Http::assertSentCount(2);
    }

    public function test_the_request_goes_to_the_checked_url_only(): void
    {
        $this->resolveTo('93.184.216.34');
        Http::fake([
            'https://acme.test/' => Http::response('', 301, ['Location' => 'https://user:pass@acme.test:443/en/?q=1#top']),
            '*' => Http::response($this->html('<p>'.$this->longText().'</p>'), 200, ['Content-Type' => 'text/html']),
        ]);

        $page = app(WebsiteReader::class)->read('acme.test');

        $this->assertSame('https://acme.test/en/?q=1', $page['url']);
        Http::assertSent(fn (Request $r) => $r->url() === 'https://acme.test/en/?q=1');
        Http::assertNotSent(fn (Request $r) => str_contains($r->url(), 'user') || str_contains($r->url(), ':443'));
    }

    public function test_a_fourth_redirect_is_not_followed(): void
    {
        $this->resolveTo('93.184.216.34');
        Http::fake([
            'https://acme.test/' => Http::response('', 302, ['Location' => '/r1']),
            'https://acme.test/r1' => Http::response('', 302, ['Location' => '/r2']),
            'https://acme.test/r2' => Http::response('', 302, ['Location' => '/r3']),
            'https://acme.test/r3' => Http::response('', 302, ['Location' => '/r4']),
            'https://acme.test/r4' => Http::response($this->html('<p>'.$this->longText().'</p>'), 200, ['Content-Type' => 'text/html']),
            '*' => Http::response('', 404),
        ]);

        $this->assertNull(app(WebsiteReader::class)->read('acme.test'));
        Http::assertNotSent(fn (Request $r) => str_ends_with($r->url(), '/r4'));
    }

    public function test_an_about_link_to_another_site_is_ignored(): void
    {
        $this->resolveTo('93.184.216.34');
        Http::fake([
            'https://acme.test/' => Http::response($this->html('<p>'.$this->longText().'</p><a href="https://other.example/about-us">About</a>'), 200, ['Content-Type' => 'text/html']),
            '*' => Http::response($this->html('<p>Other site</p>'), 200, ['Content-Type' => 'text/html']),
        ]);

        $page = app(WebsiteReader::class)->read('acme.test');

        $this->assertSame('https://acme.test/', $page['url']);
        $this->assertStringNotContainsString('Other site', $page['text']);
        Http::assertSentCount(1);
    }

    public function test_a_declared_length_above_the_cap_is_refused(): void
    {
        $this->resolveTo('93.184.216.34');
        Http::fake(['*' => Http::response($this->html('<p>'.$this->longText().'</p>'), 200, [
            'Content-Type' => 'text/html',
            'Content-Length' => (string) (WebsiteReader::MAX_BYTES + 1),
        ])]);

        $this->assertNull(app(WebsiteReader::class)->read('acme.test'));
    }

    public function test_an_undeclared_long_body_is_read_only_up_to_the_cap(): void
    {
        $this->resolveTo('93.184.216.34');
        $body = '<p>'.$this->longText().'</p><!--'.str_repeat('x', WebsiteReader::MAX_BYTES).'--><p>LATE MARKER</p>';
        Http::fake(['*' => Http::response($body, 200, ['Content-Type' => 'text/html'])]);

        $page = app(WebsiteReader::class)->read('acme.test');

        $this->assertStringContainsString('Acme builds payment apps', $page['text']);
        $this->assertStringNotContainsString('LATE MARKER', $page['text']);
    }

    public function test_the_download_stops_at_the_cap_and_the_first_part_is_kept(): void
    {
        $this->resolveTo('93.184.216.34');
        $chunks = 0;
        $body = '<p>'.$this->longText().'</p><!--'.str_repeat('x', 3_000_000).'--><p>LATE MARKER</p>';

        $page = $this->readerOver($this->curlLike($body, ['Content-Type' => 'text/html'], '93.184.216.34', $chunks))->read('acme.test');

        $this->assertStringContainsString('Acme builds payment apps', $page['text']);
        $this->assertStringNotContainsString('LATE MARKER', $page['text']);
        // 3 MB would be 46 chunks; the sink refuses the 13th (800 KB reached), so cURL stops there.
        $this->assertSame((int) ceil(WebsiteReader::MAX_BYTES / self::CHUNK), $chunks);
    }

    public function test_a_declared_length_above_the_cap_is_refused_before_any_body(): void
    {
        $this->resolveTo('93.184.216.34');
        $chunks = 0;
        $headers = ['Content-Type' => 'text/html', 'Content-Length' => (string) (WebsiteReader::MAX_BYTES + 1)];

        $page = $this->readerOver($this->curlLike($this->html('<p>'.$this->longText().'</p>'), $headers, '93.184.216.34', $chunks))->read('acme.test');

        $this->assertNull($page);
        $this->assertSame(0, $chunks);
    }

    public function test_a_connection_to_another_ip_than_the_pinned_one_is_dropped(): void
    {
        $this->resolveTo('93.184.216.34');
        $chunks = 0;

        $page = $this->readerOver($this->curlLike($this->html('<p>'.$this->longText().'</p>'), ['Content-Type' => 'text/html'], '10.0.0.5', $chunks))->read('acme.test');

        $this->assertNull($page);
    }

    public function test_the_pinned_ip_is_compared_normalised(): void
    {
        $this->resolveTo('2606:2800:220:1:248:1893:25c8:1946');
        $chunks = 0;
        $html = $this->html('<p>'.$this->longText().'</p>');

        $page = $this->readerOver($this->curlLike($html, ['Content-Type' => 'text/html'], '[2606:2800:0220:0001:0248:1893:25c8:1946]', $chunks))->read('acme.test');

        $this->assertSame('https://acme.test/', $page['url']);
    }

    public function test_the_transport_passes_other_failures_through(): void
    {
        $request = new PsrRequest('GET', 'https://acme.test/');
        $failures = [
            'connect' => new ConnectException('cURL error 7', $request),
            'on_headers abort' => new TransferFailed('on_headers', $request, new PsrResponse(200), null, ['errno' => CURLE_WRITE_ERROR]),
        ];

        foreach ($failures as $name => $failure) {
            $transport = WebsiteReader::transport(fn () => Create::rejectionFor($failure));
            try {
                $transport($request, ['sink' => 'ignored'])->wait();
                $this->fail("{$name}: expected the failure to pass through");
            } catch (Throwable $e) {
                $this->assertSame($failure, $e, $name);
            }
        }
    }

    public function test_time_left_is_shared_by_all_requests_of_a_read(): void
    {
        $this->resolveTo('93.184.216.34');
        $seen = [];
        Http::fake(function (Request $request, array $options) use (&$seen) {
            $seen[$request->url()] = $options;
            if ($request->url() === 'https://acme.test/') {
                $this->travel(25)->seconds();

                return Http::response($this->html('<p>'.$this->longText().'</p><a href="/about-us">About</a>'), 200, ['Content-Type' => 'text/html']);
            }

            return Http::response($this->html('<p>Founded in 2011.</p>'), 200, ['Content-Type' => 'text/html']);
        });

        $page = app(WebsiteReader::class)->read('acme.test');

        $this->assertStringContainsString('Founded in 2011', $page['text']);
        $this->assertLessThanOrEqual(5, $seen['https://acme.test/about-us']['timeout']);
        $this->assertGreaterThan(4, $seen['https://acme.test/about-us']['timeout']);
    }

    public function test_after_30_seconds_no_more_requests_are_made(): void
    {
        $this->resolveTo('93.184.216.34');
        Http::fake(function (Request $request) {
            if ($request->url() === 'https://acme.test/') {
                $this->travel(31)->seconds();

                return Http::response($this->html('<p>'.$this->longText().'</p><a href="/about-us">About</a>'), 200, ['Content-Type' => 'text/html']);
            }

            return Http::response($this->html('<p>Founded in 2011.</p>'), 200, ['Content-Type' => 'text/html']);
        });

        $page = app(WebsiteReader::class)->read('acme.test');

        $this->assertSame('https://acme.test/', $page['url']);
        $this->assertStringNotContainsString('Founded in 2011', $page['text']);
        Http::assertSentCount(1);
    }

    public function test_the_www_fallback_is_not_tried_after_the_deadline(): void
    {
        $this->resolveTo('93.184.216.34');
        Http::fake(function () {
            $this->travel(31)->seconds();

            return Http::response('', 503);
        });

        $this->assertUnreachable('acme.test', 'HTTP 503'); // the apex failure; www was not even tried
        Http::assertSentCount(1);
    }

    private function assertUnreachable(string $domain, string $reason): void
    {
        try {
            app(WebsiteReader::class)->read($domain);
            $this->fail("{$reason}: a network failure must not read as an unusable site");
        } catch (SiteUnreachable $e) {
            $this->assertStringContainsString($reason, $e->getMessage());
        }
    }

    public function test_network_failures_are_unreachable_not_an_unusable_site(): void
    {
        // Transient: the lead must be read again later, not get no_site for good (final review I3).
        Http::fake(fn (Request $r) => str_contains($r->url(), 'down.test')
            ? Http::response('', 503)
            : Http::failedConnection('cURL error 28: Operation timed out'));

        $this->resolveTo();
        $this->assertUnreachable('acme.test', 'dns');
        Http::assertNothingSent();

        $this->resolveTo('93.184.216.34');
        $this->assertUnreachable('acme.test', 'connect');
        $this->assertUnreachable('down.test', 'HTTP 503');
    }

    public function test_the_reason_is_the_apex_failure_not_the_www_one(): void
    {
        // Many sites have no www record: the connect timeout on the apex is what went wrong.
        $this->app->instance(HostResolver::class, new class extends HostResolver
        {
            public function resolve(string $host): array
            {
                return str_starts_with($host, 'www.') ? [] : ['93.184.216.34'];
            }
        });
        Http::fake(['*' => Http::failedConnection('cURL error 28: Operation timed out')]);

        $this->assertUnreachable('acme.test', 'connect: cURL error 28');
    }

    public function test_a_site_that_answers_on_either_start_is_a_content_outcome(): void
    {
        // The apex has no DNS record, www answers: the page is read.
        $this->app->instance(HostResolver::class, new class extends HostResolver
        {
            public function resolve(string $host): array
            {
                return str_starts_with($host, 'www.') ? ['93.184.216.34'] : [];
            }
        });
        Http::fake([
            'https://www.acme.test/' => Http::response($this->html('<p>'.$this->longText().'</p>'), 200, ['Content-Type' => 'text/html']),
            'https://www.gone.test/' => Http::response('', 404),
        ]);
        $this->assertSame('https://www.acme.test/', app(WebsiteReader::class)->read('acme.test')['url']);
        // The apex is unreachable, but www answered 404: the site is up, it has no page for us.
        $this->assertNull(app(WebsiteReader::class)->read('gone.test'));
    }

    public function test_a_regex_failure_falls_back_to_plain_tag_stripping(): void
    {
        $this->resolveTo('93.184.216.34');
        Http::fake(['*' => Http::response('<html><body><p>'.$this->longText().'</p><script>'.str_repeat('x', 50_000).'</script></body></html>', 200, ['Content-Type' => 'text/html'])]);
        $limit = (string) ini_get('pcre.backtrack_limit');

        ini_set('pcre.backtrack_limit', '1000');
        try {
            $page = app(WebsiteReader::class)->read('acme.test');
        } finally {
            ini_set('pcre.backtrack_limit', $limit);
        }

        $this->assertStringContainsString('Acme builds payment apps', $page['text'] ?? '');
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
