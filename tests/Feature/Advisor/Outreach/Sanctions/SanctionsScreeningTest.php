<?php

declare(strict_types=1);

namespace Tests\Feature\Advisor\Outreach\Sanctions;

use App\Domains\Advisor\Outreach\Models\AuditEntry;
use App\Domains\Advisor\Outreach\Models\Company;
use App\Domains\Advisor\Outreach\Services\Pipeline\SanctionsStep;
use App\Domains\Advisor\Outreach\Services\Sanctions\SanctionsDataset;
use App\Domains\Advisor\Outreach\Support\Stage;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Tests\Feature\Advisor\Outreach\OutreachTestCase;

/**
 * The pipeline's automatic sanctions screening (owner decision 2026-10-01): the server marks `clear` only when no
 * sanctioned company plausibly matches, never `hit`; a possible match stays `unchecked` for a person.
 */
class SanctionsScreeningTest extends OutreachTestCase
{
    use SanctionsFixtures;

    private Carbon $now;

    protected function setUp(): void
    {
        parent::setUp();
        $this->useSanctionsDir();
        // The dev database's own leads never enter these runs.
        Company::query()->whereNull('pipeline_parked_at')->update(['pipeline_parked_at' => now()]);
        $this->now = Carbon::create(2026, 10, 1, 9, 0, 0, 'UTC');
        $this->travelTo($this->now);
    }

    protected function tearDown(): void
    {
        $this->travelBack();
        $this->dropSanctionsDir();
        parent::tearDown();
    }

    private function installDataset(): void
    {
        $this->fakeOpenSanctions($this->sanctionsCsv($this->sanctionedRows()));
        $this->assertSame('updated', app(SanctionsDataset::class)->refresh($this->now)['outcome']);
    }

    /** @param  array<string, mixed>  $attrs */
    private function lead(string $name, array $attrs = [], ?string $brand = null): Company
    {
        $lead = $this->company($this->viloyat(), array_merge([
            'name' => $name, 'stage' => Stage::VERIFIED, 'tier' => 'B', 'domain' => 'lead-'.uniqid().'.test',
        ], $attrs));
        $lead->forceFill(['facts' => [
            'status' => 'ok', 'brand_name' => $brand ?? '', 'domain' => $lead->domain, 'what_they_do' => 'Software.',
            'facts' => [], 'source_url' => null, 'fetched_at' => $this->now->toIso8601String(), 'model' => null,
        ]])->save();
        $this->contact($lead);

        return $lead->fresh();
    }

    /** @return array<string, mixed> */
    private function screen(int $batch = 500): array
    {
        return app(SanctionsStep::class)->run($batch, Carbon::now());
    }

    public function test_a_lead_without_a_plausible_match_is_marked_clear_by_the_system(): void
    {
        $this->installDataset();
        $lead = $this->lead('Exadel Inc');

        $result = $this->screen();

        $this->assertSame(1, $result['clear']);
        $fresh = $lead->fresh();
        $this->assertSame('clear', $fresh->sanctions_status);
        $this->assertNotNull($fresh->sanctions_checked_at);
        $this->assertStringContainsString('OpenSanctions sanctions 2026-10-01T07:47', $fresh->sanctions_source);
        $this->assertStringContainsString('no match for "exadel"', $fresh->sanctions_source);
        $this->assertStringContainsString('CC BY-NC 4.0', $fresh->sanctions_source);
        $audit = AuditEntry::query()->where('action', 'company.sanctions_checked')->where('entity_id', $lead->id)->sole();
        $this->assertSame('system', $audit->actor);
        $this->assertSame('system', $audit->via);
        $this->assertSame('unchecked', $audit->payload_json['from']);
        $this->assertSame('clear', $audit->payload_json['to']);
    }

    public function test_an_exact_match_stays_unchecked_and_is_audited_with_the_candidate(): void
    {
        $this->installDataset();
        $lead = $this->lead('Rosoboronexport');

        $result = $this->screen();

        $this->assertSame(['clear' => 0, 'possible' => 1], ['clear' => $result['clear'], 'possible' => $result['possible']]);
        $this->assertSame('unchecked', $lead->fresh()->sanctions_status);
        $this->assertNull($lead->fresh()->sanctions_checked_at);
        $this->assertFalse(AuditEntry::query()->where('action', 'company.sanctions_checked')->where('entity_id', $lead->id)->exists());
        $audit = AuditEntry::query()->where('action', SanctionsStep::POSSIBLE_MATCH)->where('entity_id', $lead->id)->sole();
        $this->assertSame('system', $audit->actor);
        $this->assertSame(self::VERSION, $audit->payload_json['dataset']);
        $candidate = $audit->payload_json['candidates'][0];
        $this->assertSame('NK-roso', $candidate['entity_id']);
        $this->assertSame('Rosoboronexport', $candidate['name']);
        $this->assertSame(['ru'], $candidate['countries']);
        $this->assertContains('US OFAC Specially Designated Nationals (SDN) List', $candidate['datasets']);
    }

    public function test_a_possible_match_through_the_brand_name_stays_unchecked(): void
    {
        $this->installDataset();
        $lead = $this->lead('Acme Holding', [], 'Rosoboronexport');

        $this->screen();

        $this->assertSame('unchecked', $lead->fresh()->sanctions_status);
    }

    public function test_a_possible_match_is_audited_once_per_dataset_version(): void
    {
        $this->installDataset();
        $lead = $this->lead('Rosoboronexport Software');

        $this->screen();
        $second = $this->screen();

        $this->assertSame(0, $second['possible']);
        $this->assertSame(1, AuditEntry::query()->where('action', SanctionsStep::POSSIBLE_MATCH)->where('entity_id', $lead->id)->count());
    }

    public function test_leads_already_clear_or_hit_are_untouched(): void
    {
        $this->installDataset();
        $clear = $this->lead('Clear Corp', ['sanctions_status' => 'clear']);
        $clear->forceFill(['sanctions_source' => 'checked by a person', 'sanctions_checked_at' => $this->now->copy()->subDay()])->save();
        $hit = $this->lead('Rosoboronexport', ['sanctions_status' => 'hit']);

        $result = $this->screen();

        $this->assertSame(0, $result['clear'] + $result['possible']);
        $this->assertSame('checked by a person', $clear->fresh()->sanctions_source);
        $this->assertSame('hit', $hit->fresh()->sanctions_status);
        $this->assertFalse(AuditEntry::query()->whereIn('entity_id', [$clear->id, $hit->id])->where('action', 'like', 'company.sanctions%')->exists());
    }

    public function test_leads_without_facts_wait_so_the_brand_name_is_screened_too(): void
    {
        $this->installDataset();
        $lead = $this->lead('Waiting Facts Ltd');
        $lead->forceFill(['facts' => null])->save();

        $this->assertSame(0, $this->screen()['clear']);
        $this->assertSame('unchecked', $lead->fresh()->sanctions_status);
    }

    public function test_parked_leads_and_tiers_without_letters_are_not_screened(): void
    {
        $this->installDataset();
        config(['outreach.letter_tiers' => ['A', 'B']]);
        $parked = $this->lead('Parked Corp');
        $parked->forceFill(['pipeline_parked_at' => now()])->save();
        $tierC = $this->lead('Tier C Corp', ['tier' => 'C']);

        $this->screen();

        $this->assertSame('unchecked', $parked->fresh()->sanctions_status);
        $this->assertSame('unchecked', $tierC->fresh()->sanctions_status);
    }

    public function test_a_stale_dataset_screens_nothing(): void
    {
        $this->installDataset();
        $lead = $this->lead('Exadel Inc');
        $this->travelTo(Carbon::parse('2026-10-04T07:48:00Z')); // data from 2026-10-01T07:47:01: older than 3 days

        $result = $this->screen();

        $this->assertSame(0, $result['clear']);
        $this->assertStringStartsWith('stale', (string) $result['stopped']);
        $this->assertSame('unchecked', $lead->fresh()->sanctions_status);
    }

    public function test_a_missing_dataset_is_downloaded_on_demand(): void
    {
        $this->fakeOpenSanctions($this->sanctionsCsv($this->sanctionedRows()));
        $lead = $this->lead('Exadel Inc');

        $result = $this->screen();

        $this->assertSame(1, $result['clear']);
        $this->assertSame('clear', $lead->fresh()->sanctions_status);
    }

    public function test_a_missing_dataset_that_cannot_be_downloaded_screens_nothing(): void
    {
        Http::fake(['*' => Http::response('down', 503)]);
        $lead = $this->lead('Exadel Inc');

        $result = $this->screen();

        $this->assertSame(0, $result['clear']);
        $this->assertStringStartsWith('missing', (string) $result['stopped']);
        $this->assertSame('unchecked', $lead->fresh()->sanctions_status);
    }

    public function test_it_does_nothing_while_disabled(): void
    {
        $this->installDataset();
        config(['outreach.sanctions.enabled' => false]);
        $lead = $this->lead('Exadel Inc');

        $this->assertSame('disabled', $this->screen()['stopped']);
        $this->assertSame('unchecked', $lead->fresh()->sanctions_status);
    }

    public function test_a_run_takes_at_most_the_batch(): void
    {
        $this->installDataset();
        $this->lead('First Corp');
        $this->lead('Second Corp');

        $this->assertSame(1, $this->screen(1)['clear']);
    }

    public function test_the_pipeline_screens_before_reading_facts(): void
    {
        $this->installDataset();
        config(['outreach.pipeline.enabled' => true, 'outreach.pipeline.approved_templates' => []]);
        $lead = $this->lead('Exadel Inc');

        $this->artisan('outreach:pipeline')->expectsOutputToContain('sanctions: {"clear":1')->assertSuccessful();

        $this->assertSame('clear', $lead->fresh()->sanctions_status);
    }

    public function test_the_sending_page_shows_todays_results_the_dataset_date_and_possible_matches(): void
    {
        $this->installDataset();
        $this->lead('Exadel Inc');
        $possible = $this->lead('Rosoboronexport Software');
        $this->screen();

        $json = $this->actingAs($this->viloyat(), 'sanctum')->getJson('/api/advisor/outreach/sending/pipeline')->assertOk()->json();

        $this->assertGreaterThanOrEqual(1, $json['sanctions_today']['clear']);
        $this->assertGreaterThanOrEqual(1, $json['sanctions_today']['possible']);
        $this->assertSame(self::UPDATED_AT, $json['sanctions']['dataset_updated_at']);
        $this->assertFalse($json['sanctions']['stale']);
        $this->assertTrue($json['sanctions']['enabled']);
        $row = collect($json['sanctions']['possible'])->firstWhere('company_id', $possible->id);
        $this->assertNotNull($row);
        $this->assertSame('Rosoboronexport', $row['matched']);
        $this->assertSame($possible->name, $row['name']);
        $this->assertGreaterThanOrEqual(1, $json['sanctions']['possible_total']);
    }

    public function test_the_preview_lists_what_the_step_would_do_and_writes_nothing(): void
    {
        $this->installDataset();
        $clear = $this->lead('Exadel Inc');
        $possible = $this->lead('Rosoboronexport Software', ['domain' => 'roso-soft.test']);
        config(['outreach.sanctions.enabled' => false]); // the preview works while the step is off

        $this->artisan('outreach:sanctions-preview')
            ->expectsOutputToContain('2 leads: 1 clear, 1 possible match (nothing written)')
            ->expectsOutputToContain('Rosoboronexport Software (roso-soft.test): Rosoboronexport [NK-roso]')
            ->assertSuccessful();

        $this->assertSame('unchecked', $clear->fresh()->sanctions_status);
        $this->assertSame('unchecked', $possible->fresh()->sanctions_status);
        $this->assertFalse(AuditEntry::query()->whereIn('entity_id', [$clear->id, $possible->id])->where('action', 'like', 'company.sanctions%')->exists());
    }

    public function test_the_preview_refuses_stale_data(): void
    {
        $this->installDataset();
        $this->travelTo(Carbon::parse('2026-10-05T00:00:00Z'));

        $this->artisan('outreach:sanctions-preview')->expectsOutputToContain('stale')->assertFailed();
    }

    public function test_a_possible_match_leaves_the_list_once_a_person_decides(): void
    {
        $this->installDataset();
        $possible = $this->lead('Rosoboronexport Software');
        $this->screen();
        $possible->forceFill(['sanctions_status' => 'clear'])->save();

        $json = $this->actingAs($this->viloyat(), 'sanctum')->getJson('/api/advisor/outreach/sending/pipeline')->assertOk()->json();

        $this->assertNull(collect($json['sanctions']['possible'])->firstWhere('company_id', $possible->id));
    }
}
