<?php

declare(strict_types=1);

namespace Tests\Feature\Advisor\Outreach\Pipeline;

use App\Domains\Advisor\Outreach\Models\AuditEntry;
use App\Domains\Advisor\Outreach\Models\Company;
use App\Domains\Advisor\Outreach\Models\Message;
use App\Domains\Advisor\Outreach\Models\Suppression;
use App\Domains\Advisor\Outreach\Services\Letters\LetterTemplates;
use App\Domains\Advisor\Outreach\Services\Pipeline\AiNodeUnavailable;
use App\Domains\Advisor\Outreach\Services\Pipeline\DraftStep;
use App\Domains\Advisor\Outreach\Services\Pipeline\FactsStep;
use App\Domains\Advisor\Outreach\Services\Pipeline\HostResolver;
use App\Domains\Advisor\Outreach\Services\Pipeline\VerifyStep;
use App\Domains\Advisor\Outreach\Support\Stage;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Tests\Feature\Advisor\Outreach\OutreachTestCase;

/** Spec 2026-09-29 §4: verify → facts → draft, as the system, drafts only. */
class PipelineStepsTest extends OutreachTestCase
{
    private const HOOK = 'Acme Soft builds payment apps for banks in the Baltic states from its offices in Riga and Vilnius.';

    protected function setUp(): void
    {
        parent::setUp();
        // The dev database has other leads: park them so each test sees only its own (rolled back after).
        Company::query()->whereNull('pipeline_parked_at')->update(['pipeline_parked_at' => now()]);
        config([
            'outreach.pipeline.ai_node_url' => 'http://node.test',
            'outreach.pipeline.approved_templates' => ['en' => LetterTemplates::fingerprint('en')],
            'outreach.pipeline.max_hook_attempts' => 3,
            'outreach.pipeline.draft_limit' => 0,
        ]);
        $this->app->instance(HostResolver::class, new class extends HostResolver
        {
            public function resolve(string $host): array
            {
                return ['93.184.216.34'];
            }
        });
    }

    private function lead(array $attrs = []): Company
    {
        $company = $this->company($this->viloyat(), $attrs + [
            'name' => 'Acme Soft', 'domain' => 'acme-'.uniqid().'.test', 'tier' => 'A', 'industry' => 'software',
            'stage' => Stage::VERIFIED, 'sanctions_status' => 'clear', 'country_code' => $this->isolatedCountry()->code,
        ]);
        $this->contact($company, ['full_name' => 'Jane Doe', 'role_type' => 'cto']);

        return $company;
    }

    private function withFacts(Company $company, string $status = 'ok'): Company
    {
        $company->forceFill(['facts' => [
            'what_they_do' => 'Acme Soft builds payment apps for banks.', 'facts' => ['Offices in Riga and Vilnius.'],
            'source_url' => 'https://'.$company->domain.'/', 'fetched_at' => now()->toIso8601String(), 'model' => 'qwen3.6', 'status' => $status,
        ]])->save();

        return $company->fresh();
    }

    public function test_verify_moves_only_leads_with_a_verified_active_contact(): void
    {
        $ready = $this->lead(['stage' => Stage::FOUND]);
        $unverified = $this->company($this->viloyat(), ['stage' => Stage::FOUND]);
        $this->contact($unverified, ['email_status' => 'unknown']);

        $this->assertSame(1, app(VerifyStep::class)->run(200));

        $this->assertSame(Stage::VERIFIED, $ready->fresh()->stage);
        $this->assertSame(Stage::FOUND, $unverified->fresh()->stage);
        $this->assertTrue(AuditEntry::query()->where('entity_id', $ready->id)->where('action', 'company.stage_changed')->where('actor', 'system')->exists());
    }

    public function test_facts_are_read_from_the_site_or_marked_no_site(): void
    {
        $withSite = $this->lead();
        $noSite = $this->lead();
        Http::fake([
            'https://'.$withSite->domain.'/' => Http::response('<html><body><p>'.str_repeat('Acme Soft builds payment apps for banks. ', 8).'</p></body></html>', 200, ['Content-Type' => 'text/html']),
            'https://'.$noSite->domain.'/*' => Http::response('', 404),
            'https://www.'.$noSite->domain.'/*' => Http::response('', 404),
            'node.test/outreach/facts' => Http::response(['what_they_do' => 'Acme Soft builds payment apps for banks.', 'facts' => ['Offices in Riga.'], 'enough' => true, 'model' => 'qwen3.6']),
        ]);

        $counts = app(FactsStep::class)->run(20, Carbon::now());

        $this->assertSame(['ok' => 1, 'thin' => 0, 'no_site' => 1], $counts);
        $this->assertSame('ok', $withSite->fresh()->facts['status']);
        $this->assertSame(['Offices in Riga.'], $withSite->fresh()->facts['facts']);
        $this->assertSame('no_site', $noSite->fresh()->facts['status']);
        Http::assertSentCount(4); // site, facts call, 2 misses for the no-site lead (home + www)
    }

    public function test_a_down_node_leaves_facts_untouched(): void
    {
        $lead = $this->lead();
        Http::fake([
            'https://'.$lead->domain.'/' => Http::response('<html><body><p>'.str_repeat('Acme Soft builds payment apps. ', 10).'</p></body></html>', 200, ['Content-Type' => 'text/html']),
            'node.test/*' => Http::failedConnection('refused'),
        ]);

        $this->expectException(AiNodeUnavailable::class);
        try {
            app(FactsStep::class)->run(20, Carbon::now());
        } finally {
            $this->assertNull($lead->fresh()->facts);
        }
    }

    public function test_draft_uses_the_ai_sentence_and_creates_three_local_ai_drafts(): void
    {
        $lead = $this->withFacts($this->lead());
        Http::fake(['node.test/outreach/hook' => Http::response(['ok' => true, 'sentence' => self::HOOK, 'problems' => []])]);

        $counts = app(DraftStep::class)->run(20, Carbon::now());

        $this->assertSame(1, $counts['drafted']);
        $messages = Message::query()->whereIn('contact_id', $lead->contacts()->pluck('id'))->orderBy('sequence_step')->get();
        $this->assertCount(3, $messages);
        $this->assertSame(['local_ai'], $messages->pluck('drafted_by')->unique()->values()->all());
        $this->assertSame([Message::DRAFT], $messages->pluck('status')->unique()->values()->all());
        $this->assertStringContainsString(self::HOOK.' That is why', $messages[0]->body);
        $this->assertStringStartsWith('Dear Jane Doe,', $messages[0]->body);
        $this->assertSame('A software development centre for Acme Soft in Khorezm, Uzbekistan', $messages[0]->subject);
        $this->assertSame(Stage::AWAITING_APPROVAL, $lead->fresh()->stage);
    }

    public function test_a_rejected_sentence_is_retried_then_replaced_by_the_fallback(): void
    {
        $lead = $this->withFacts($this->lead());
        // The node says ok, but the server's own check finds a banned word: never trust the node.
        Http::fake(['node.test/outreach/hook' => Http::response(['ok' => true, 'sentence' => str_replace('banks', 'banks in Uzbekistan', self::HOOK), 'problems' => []])]);
        $step = app(DraftStep::class);

        $this->assertSame(1, $step->run(20, Carbon::now())['retry']);
        $this->assertSame(1, $step->run(20, Carbon::now())['retry']);
        $this->assertSame(2, $lead->fresh()->pipeline_attempts);
        $this->assertStringContainsString('banned:place', $lead->fresh()->pipeline_error);

        $this->assertSame(1, $step->run(20, Carbon::now())['fallback']);
        $body = Message::query()->whereIn('contact_id', $lead->contacts()->pluck('id'))->where('sequence_step', 1)->value('body');
        $this->assertStringContainsString('Acme Soft came to our attention as a company working in software development.', $body);
        $this->assertSame(0, $lead->fresh()->pipeline_attempts);
    }

    public function test_a_node_refusal_for_one_lead_does_not_stop_the_run(): void
    {
        $lead = $this->withFacts($this->lead());
        Http::fake(['node.test/outreach/hook' => Http::response(['detail' => 'validation'], 422)]);

        $counts = app(DraftStep::class)->run(20, Carbon::now());

        $this->assertSame(1, $counts['retry']);
        $this->assertSame(1, $lead->fresh()->pipeline_attempts);
        $this->assertStringContainsString('node_rejected', $lead->fresh()->pipeline_error);
    }

    public function test_no_site_goes_straight_to_the_fallback_without_calling_the_node(): void
    {
        $this->withFacts($this->lead(), 'no_site');
        Http::fake();

        $this->assertSame(1, app(DraftStep::class)->run(20, Carbon::now())['fallback']);
        Http::assertNothingSent();
    }

    public function test_unapproved_languages_wait_and_unclear_sanctions_are_not_picked(): void
    {
        $ru = $this->isolatedCountry();
        $ru->forceFill(['default_language' => 'ru'])->save();
        $this->withFacts($this->lead(['country_code' => $ru->code]));
        $this->withFacts($this->lead(['sanctions_status' => 'unchecked']));
        Http::fake();

        $counts = app(DraftStep::class)->run(20, Carbon::now());

        $this->assertSame(1, $counts['unapproved']);
        $this->assertSame(0, $counts['drafted'] + $counts['fallback']);
        Http::assertNothingSent();
    }

    public function test_series_refusals_park_the_lead_for_a_person(): void
    {
        $lead = $this->withFacts($this->lead(), 'no_site');
        Suppression::query()->create(['email' => strtolower((string) $lead->contacts()->value('email')), 'reason' => 'unsubscribed']);

        $this->assertSame(1, app(DraftStep::class)->run(20, Carbon::now())['parked']);
        $this->assertNotNull($lead->fresh()->pipeline_parked_at);
        $this->assertStringStartsWith('series:', $lead->fresh()->pipeline_error);
    }

    public function test_the_shadow_limit_stops_drafting(): void
    {
        config(['outreach.pipeline.draft_limit' => 1]);
        $this->withFacts($this->lead(), 'no_site');
        $this->withFacts($this->lead(['name' => 'Beta Soft']), 'no_site');
        Http::fake();

        $counts = app(DraftStep::class)->run(20, Carbon::now());

        $this->assertSame(1, $counts['fallback']);
        $this->assertSame(1, $counts['limit']);
    }
}
