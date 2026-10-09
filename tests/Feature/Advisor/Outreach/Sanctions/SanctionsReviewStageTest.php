<?php

declare(strict_types=1);

namespace Tests\Feature\Advisor\Outreach\Sanctions;

use App\Domains\Advisor\Outreach\Models\AuditEntry;
use App\Domains\Advisor\Outreach\Models\Company;
use App\Domains\Advisor\Outreach\Services\AuditLogger;
use App\Domains\Advisor\Outreach\Services\Letters\LetterTemplates;
use App\Domains\Advisor\Outreach\Services\Pipeline\PipelineQueries;
use App\Domains\Advisor\Outreach\Services\Pipeline\SanctionsStep;
use App\Domains\Advisor\Outreach\Services\StageMachine;
use App\Domains\Advisor\Outreach\Support\Actor;
use App\Domains\Advisor\Outreach\Support\RuleViolation;
use App\Domains\Advisor\Outreach\Support\Stage;
use Illuminate\Support\Carbon;
use Tests\Feature\Advisor\Outreach\OutreachTestCase;

/**
 * «Санкция кўриги» (owner decision 2026-10-03): a verified lead with an undecided possible sanctions match waits in
 * its own stage instead of filling «Текширилди»; the system moves it in and back, a person only decides.
 */
class SanctionsReviewStageTest extends OutreachTestCase
{
    use SanctionsFixtures;
    use ScreensLeads;

    private const BASE = '/api/advisor/outreach';

    private Carbon $now;

    protected function setUp(): void
    {
        parent::setUp();
        $this->useSanctionsDir();
        // The dev database's own leads never enter these runs.
        Company::query()->whereNull('pipeline_parked_at')->update(['pipeline_parked_at' => now()]);
        // Independent of the committed template approvals (the owner re-approves edited texts separately).
        config(['outreach.pipeline.approved_templates' => ['en' => LetterTemplates::fingerprint('en')]]);
        $this->now = Carbon::create(2026, 10, 3, 9, 0, 0, 'UTC');
        $this->travelTo($this->now);
    }

    protected function tearDown(): void
    {
        $this->travelBack();
        $this->dropSanctionsDir();
        parent::tearDown();
    }

    public function test_a_possible_match_moves_the_lead_to_sanctions_review_and_a_clear_one_stays_verified(): void
    {
        $this->installDataset();
        $flagged = $this->lead('Rosoboronexport');
        $clear = $this->lead('Exadel Inc');

        $result = $this->screen();

        $this->assertSame(1, $result['possible']);
        $this->assertSame(Stage::SANCTIONS_REVIEW, $flagged->fresh()->stage);
        $this->assertSame('unchecked', $flagged->fresh()->sanctions_status);
        $this->assertSame(Stage::VERIFIED, $clear->fresh()->stage);
        $move = AuditEntry::query()->where('action', 'company.stage_changed')->where('entity_id', $flagged->id)->sole();
        $this->assertSame('system', $move->actor);
        $this->assertEquals(['from' => Stage::VERIFIED, 'to' => Stage::SANCTIONS_REVIEW, 'reason' => 'sanctions_possible_match'], $move->payload_json);
    }

    public function test_a_person_marking_it_clear_puts_it_back_in_verified(): void
    {
        $this->installDataset();
        $lead = $this->lead('Rosoboronexport');
        $this->screen();

        $this->actingAs($this->viloyat(), 'sanctum')
            ->postJson(self::BASE.'/companies/'.$lead->id.'/sanctions', ['status' => 'clear', 'source' => 'Checked by hand: another company'])
            ->assertOk();

        $fresh = $lead->fresh();
        $this->assertSame('clear', $fresh->sanctions_status);
        $this->assertSame(Stage::VERIFIED, $fresh->stage);
        $back = AuditEntry::query()->where('action', 'company.stage_changed')->where('entity_id', $lead->id)
            ->whereRaw("payload_json->>'to' = ?", [Stage::VERIFIED])->sole();
        $this->assertSame('sanctions_cleared', $back->payload_json['reason']);
        // Back in line for its letters: the draft step sees it, the sanctions queue no longer does.
        $this->assertTrue(app(PipelineQueries::class)->toDraft()->whereKey($lead->id)->exists());
        $this->assertFalse(app(PipelineQueries::class)->waitingSanctions()->whereKey($lead->id)->exists());
    }

    public function test_the_bulk_review_clear_puts_the_leads_back_in_verified(): void
    {
        $this->installDataset();
        $lead = $this->lead('Romashka Software');
        $this->screen();
        $this->assertSame(Stage::SANCTIONS_REVIEW, $lead->fresh()->stage);
        $record = AuditEntry::query()->where('entity_id', $lead->id)->where('action', SanctionsStep::POSSIBLE_MATCH)->sole();

        $this->actingAs($this->viloyat(), 'sanctum')->postJson(self::BASE.'/sanctions/review/clear', [
            'items' => [['company_id' => $lead->id, 'record_id' => $record->id]], 'confirm' => true,
        ])->assertOk()->assertJsonPath('totals.cleared', 1);

        $this->assertSame(Stage::VERIFIED, $lead->fresh()->stage);
    }

    public function test_a_hit_blocks_the_lead_from_sanctions_review(): void
    {
        $this->installDataset();
        $lead = $this->lead('Rosoboronexport');
        $this->screen();

        $this->actingAs($this->viloyat(), 'sanctum')
            ->postJson(self::BASE.'/companies/'.$lead->id.'/sanctions', ['status' => 'hit', 'source' => 'OFAC SDN: the same company'])
            ->assertOk();

        $this->assertSame(Stage::BLOCKED_SANCTIONS, $lead->fresh()->stage);
    }

    public function test_nobody_moves_a_lead_into_or_out_of_sanctions_review_by_hand(): void
    {
        $this->assertSame([Stage::VERIFIED], array_values(array_intersect(Stage::nextFor(Stage::SANCTIONS_REVIEW, Stage::VIA_SYSTEM), [Stage::VERIFIED])));
        foreach ([Stage::VIA_UI, Stage::VIA_MCP] as $via) {
            $this->assertFalse(Stage::allows(Stage::VERIFIED, Stage::SANCTIONS_REVIEW, $via), $via);
            $this->assertFalse(Stage::allows(Stage::SANCTIONS_REVIEW, Stage::VERIFIED, $via), $via);
            $this->assertFalse(Stage::allows(Stage::SANCTIONS_REVIEW, Stage::AWAITING_APPROVAL, $via), $via);
        }
        // Unsubscribe and a sanctions hit still apply to a lead waiting here.
        $this->assertTrue(Stage::allows(Stage::SANCTIONS_REVIEW, Stage::CLOSED_UNSUBSCRIBED, Stage::VIA_UI));
        $this->assertTrue(Stage::allows(Stage::SANCTIONS_REVIEW, Stage::BLOCKED_SANCTIONS, Stage::VIA_SYSTEM));

        $lead = $this->lead('Waiting Ltd', ['stage' => Stage::SANCTIONS_REVIEW]);
        $this->actingAs($this->viloyat(), 'sanctum')
            ->postJson(self::BASE.'/companies/'.$lead->id.'/stage', ['to' => Stage::VERIFIED])
            ->assertStatus(422);
        $this->assertSame(Stage::SANCTIONS_REVIEW, $lead->fresh()->stage);
    }

    public function test_the_system_never_moves_an_undecided_lead_back_or_a_decided_one_in(): void
    {
        $machine = app(StageMachine::class);
        $waiting = $this->lead('Waiting Ltd', ['stage' => Stage::SANCTIONS_REVIEW]);
        $clear = $this->lead('Clear Ltd', ['sanctions_status' => 'clear']);

        $this->assertRefused(fn () => $machine->apply(Actor::system(), $waiting->fresh(), Stage::VERIFIED));
        $this->assertRefused(fn () => $machine->apply(Actor::system(), $clear->fresh(), Stage::SANCTIONS_REVIEW));
        $this->assertSame(Stage::SANCTIONS_REVIEW, $waiting->fresh()->stage);
        $this->assertSame(Stage::VERIFIED, $clear->fresh()->stage);
    }

    public function test_the_hold_command_moves_the_leads_flagged_before_the_stage_existed(): void
    {
        $flagged = $this->lead('Flagged Earlier');
        $this->flag($flagged);
        $decided = $this->lead('Decided Ltd', ['sanctions_status' => 'clear']);
        $this->flag($decided);
        $unflagged = $this->lead('Never Flagged');

        $this->artisan('outreach:sanctions-hold --dry-run')->expectsOutputToContain('1 leads would move')->assertSuccessful();
        $this->assertSame(Stage::VERIFIED, $flagged->fresh()->stage);

        $this->artisan('outreach:sanctions-hold')->expectsOutputToContain('Moved 1 lead to sanctions_review')->assertSuccessful();

        $this->assertSame(Stage::SANCTIONS_REVIEW, $flagged->fresh()->stage);
        $this->assertSame(Stage::VERIFIED, $decided->fresh()->stage);
        $this->assertSame(Stage::VERIFIED, $unflagged->fresh()->stage);
    }

    public function test_each_screening_run_first_moves_flagged_leads_still_in_verified(): void
    {
        $this->installDataset();
        $flagged = $this->lead('Flagged Earlier');
        $this->flag($flagged);

        $result = $this->screen();

        $this->assertSame(1, $result['held']);
        $this->assertSame(Stage::SANCTIONS_REVIEW, $flagged->fresh()->stage);
    }

    public function test_a_waiting_lead_is_screened_again_against_new_data_but_never_cleared_by_the_system(): void
    {
        $this->installDataset();
        $lead = $this->lead('Rosoboronexport');
        $this->screen();

        $this->installDataset(version: '20261003074700-kru', updatedAt: '2026-10-03T07:47:00', at: $this->now->copy()->addDay());
        $this->travelTo($this->now->copy()->addDay());
        $result = $this->screen();

        $this->assertSame(1, $result['possible']);
        $this->assertSame(2, AuditEntry::query()->where('entity_id', $lead->id)->where('action', SanctionsStep::POSSIBLE_MATCH)->count());
        $this->assertSame(Stage::SANCTIONS_REVIEW, $lead->fresh()->stage);
        $this->assertSame('unchecked', $lead->fresh()->sanctions_status);
    }

    public function test_the_queues_count_waiting_leads_and_the_board_shows_their_column(): void
    {
        $this->installDataset();
        $lead = $this->lead('Rosoboronexport');
        $this->screen();

        $this->assertTrue(app(PipelineQueries::class)->waitingSanctions()->whereKey($lead->id)->exists());
        $columns = collect($this->actingAs($this->viloyat(), 'sanctum')->getJson(self::BASE.'/companies/board?per_stage=50')->assertOk()->json('columns'));
        $stages = $columns->pluck('stage')->all();
        $this->assertSame(Stage::SANCTIONS_REVIEW, $stages[array_search(Stage::VERIFIED, $stages, true) + 1]);
        $column = $columns->firstWhere('stage', Stage::SANCTIONS_REVIEW);
        $this->assertContains($lead->id, array_column($column['items'], 'id'));
        // A person cannot drag a card out of it to the pipeline: only unsubscribe and a sanctions block apply.
        $this->assertSame([], array_values(array_diff($column['next_stages'], [Stage::CLOSED_UNSUBSCRIBED, Stage::BLOCKED_SANCTIONS])));
    }

    /** A possible-match record as the screening writes it, with a candidate. */
    private function flag(Company $lead): void
    {
        app(AuditLogger::class)->log(Actor::system(), SanctionsStep::POSSIBLE_MATCH, 'company', $lead->id, [
            'dataset' => 'v-earlier', 'dataset_updated_at' => '2026-10-02T07:47:00',
            'screened' => [['kind' => 'name', 'name' => mb_strtolower($lead->name)]],
            'candidates' => [['entity_id' => 'NK-x', 'name' => 'Somebody Listed']], 'candidates_total' => 1, 'held' => null,
        ]);
    }

    private function assertRefused(callable $move): void
    {
        try {
            $move();
            $this->fail('The move was not refused.');
        } catch (RuleViolation $e) {
            $this->assertSame(RuleViolation::TRANSITION_PRECONDITION, $e->reason);
        }
    }
}
