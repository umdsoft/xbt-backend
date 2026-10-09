<?php

declare(strict_types=1);

namespace Tests\Feature\Advisor\Outreach\Pipeline;

use App\Domains\Advisor\Outreach\Models\AuditEntry;
use App\Domains\Advisor\Outreach\Models\Company;
use App\Domains\Advisor\Outreach\Services\Letters\LetterTemplates;
use App\Domains\Advisor\Outreach\Services\Pipeline\FactsStep;
use App\Domains\Advisor\Outreach\Services\Pipeline\HostResolver;
use App\Domains\Advisor\Outreach\Services\Pipeline\PipelineQueries;
use App\Domains\Advisor\Outreach\Services\Pipeline\SiteUnreachable;
use App\Domains\Advisor\Outreach\Services\Pipeline\WebsiteReader;
use App\Domains\Advisor\Outreach\Support\Stage;
use Closure;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Promise\Create;
use GuzzleHttp\Promise\PromiseInterface;
use GuzzleHttp\Psr7\Response as PsrResponse;
use GuzzleHttp\TransferStats;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Psr\Http\Message\RequestInterface;
use Tests\Feature\Advisor\Outreach\OutreachTestCase;

/**
 * Owner decision 2026-10-04: every verified lead gets a letter. A site whose certificate chain cURL cannot verify is
 * read once more without verification; a lead parked because its site stayed unreachable gets `no_site` facts and
 * goes on to the sanctions screening and a no-facts letter.
 */
class UnreachableSitesTest extends OutreachTestCase
{
    private const IP = '93.184.216.34';

    protected function setUp(): void
    {
        parent::setUp();
        // The dev database's own leads never enter these runs.
        Company::query()->whereNull('pipeline_parked_at')->update(['pipeline_parked_at' => now()]);
        $this->app->instance(HostResolver::class, new class extends HostResolver
        {
            public function resolve(string $host): array
            {
                return [UnreachableSitesTest::publicIp()];
            }
        });
    }

    public static function publicIp(): string
    {
        return self::IP;
    }

    /** cURL stand-in: `error` while certificates are verified (null: answers), the page once they are not. */
    private function curl(?string $error, array &$seen): Closure
    {
        return function (RequestInterface $request, array $options) use ($error, &$seen): PromiseInterface {
            $verify = $options['verify'] ?? true;
            $seen[] = $verify;
            if ($error !== null && $verify !== false) {
                return Create::rejectionFor(new ConnectException($error, $request));
            }
            $html = '<html><body><p>'.str_repeat('Acme builds payment apps for banks in the Baltics. ', 6).'</p></body></html>';
            $options['sink']->write($html);
            $response = new PsrResponse(200, ['Content-Type' => 'text/html'], $options['sink']);
            $options['on_stats'](new TransferStats($request, $response, 0.1, null, ['primary_ip' => self::IP]));

            return Create::promiseFor($response);
        };
    }

    public function test_a_certificate_curl_cannot_verify_is_read_once_more_without_verification(): void
    {
        $seen = [];
        $reader = new WebsiteReader(app(HostResolver::class), $this->curl('cURL error 60: SSL certificate problem: unable to get local issuer certificate', $seen));

        $page = $reader->read('acme.test');

        $this->assertNotNull($page);
        $this->assertStringContainsString('payment apps', $page['text']);
        $this->assertSame([true, false], array_slice($seen, 0, 2));
    }

    public function test_other_network_errors_are_never_retried_without_verification(): void
    {
        $seen = [];
        $reader = new WebsiteReader(app(HostResolver::class), $this->curl('cURL error 28: Connection timed out after 6001 milliseconds', $seen));

        try {
            $reader->read('acme.test');
            $this->fail('An unreachable site must throw.');
        } catch (SiteUnreachable) {
            $this->assertNotContains(false, $seen);
        }
    }

    public function test_a_lead_parked_for_an_unreachable_site_gets_no_site_facts_and_goes_on(): void
    {
        $lead = $this->parkedLead('facts: site_unreachable: dns: gone.test does not resolve');
        $otherPark = $this->parkedLead('draft: node rejected the sentence three times');
        Http::fake();

        $counts = app(FactsStep::class)->run(20, Carbon::now());

        $this->assertSame(1, $counts['no_site']);
        $fresh = $lead->fresh();
        $this->assertNull($fresh->pipeline_parked_at);
        $this->assertSame(0, (int) $fresh->pipeline_errors);
        $this->assertSame('no_site', $fresh->facts['status']);
        $this->assertSame($lead->domain, $fresh->facts['domain']);
        $this->assertStringContainsString('does not resolve', $fresh->facts['unreachable']);
        $audit = AuditEntry::query()->where('action', 'company.facts_extracted')->where('entity_id', $lead->id)->sole();
        $this->assertSame('system', $audit->actor);
        // On to the sanctions screening (still unchecked) and, once clear, a letter; never read again for facts.
        $queries = app(PipelineQueries::class);
        $this->assertTrue($queries->waitingSanctions()->whereKey($lead->id)->exists());
        $this->assertFalse($queries->toFacts()->whereKey($lead->id)->exists());
        $fresh->forceFill(['sanctions_status' => 'clear'])->save();
        // Independent of the committed template approvals (the owner re-approves edited texts separately).
        config(['outreach.pipeline.approved_templates' => ['en' => LetterTemplates::fingerprint('en')]]);
        $this->assertTrue($queries->toDraft()->whereKey($lead->id)->exists());

        $this->assertNotNull($otherPark->fresh()->pipeline_parked_at);
        $this->assertNull($otherPark->fresh()->facts);
    }

    private function parkedLead(string $error): Company
    {
        $lead = $this->company($this->viloyat(), ['name' => 'Gone '.uniqid(), 'stage' => Stage::VERIFIED, 'tier' => 'B', 'domain' => 'gone-'.uniqid().'.test']);
        $this->contact($lead);
        $lead->forceFill(['pipeline_parked_at' => now(), 'pipeline_errors' => 3, 'pipeline_error' => $error])->save();

        return $lead->fresh();
    }
}
