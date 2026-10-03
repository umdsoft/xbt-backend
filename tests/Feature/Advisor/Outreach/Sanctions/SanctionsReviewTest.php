<?php

declare(strict_types=1);

namespace Tests\Feature\Advisor\Outreach\Sanctions;

use App\Domains\Advisor\Outreach\Mcp\OutreachServer;
use App\Domains\Advisor\Outreach\Models\AuditEntry;
use App\Domains\Advisor\Outreach\Models\Company;
use App\Domains\Advisor\Outreach\Services\AuditLogger;
use App\Domains\Advisor\Outreach\Services\Pipeline\SanctionsStep;
use App\Domains\Advisor\Outreach\Services\Sanctions\SanctionsReview;
use App\Domains\Advisor\Outreach\Support\Actor;
use App\Domains\Advisor\Outreach\Support\RuleViolation;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use ReflectionClass;
use Tests\Feature\Advisor\Outreach\OutreachTestCase;

/**
 * Owner decision 2026-10-02: a person clears the obvious false possible matches of the automatic sanctions screening
 * in one go. Every decision still goes through SanctionsService::mark as that person; only leads that are `unchecked`
 * with a possible-match record can be cleared here, and `hit` stays a per-company decision in the company card.
 *
 * The dev database's leads may be in the list too: each test looks only at its own rows.
 */
class SanctionsReviewTest extends OutreachTestCase
{
    use SanctionsFixtures;
    use ScreensLeads;

    private const LIST = '/api/advisor/outreach/sanctions/review';

    private const CLEAR = '/api/advisor/outreach/sanctions/review/clear';

    private Carbon $now;

    private User $person;

    protected function setUp(): void
    {
        parent::setUp();
        $this->useSanctionsDir();
        // The dev database's own leads never enter these screening runs.
        Company::query()->whereNull('pipeline_parked_at')->update(['pipeline_parked_at' => now()]);
        $this->now = Carbon::create(2026, 10, 1, 9, 0, 0, 'UTC');
        $this->travelTo($this->now);
        $this->person = $this->viloyat();
        config(['outreach.blocked_countries' => ['RU', 'BY']]);
    }

    protected function tearDown(): void
    {
        $this->travelBack();
        $this->dropSanctionsDir();
        parent::tearDown();
    }

    /** @return array<string, Company> flagged leads (two strong, two not), a clear one and an unscreened one */
    private function flagged(): array
    {
        $this->installDataset();
        $leads = [
            'exact' => $this->lead('Rosoboronexport'),                            // strong: equals the listed name
            'brand' => $this->lead('Acme Holding', [], 'Rosoboronexport'),        // strong: the site's brand equals it
            'tokens' => $this->lead('Rosoboronexport Software'),                  // the listed name inside ours
            'romashka' => $this->lead('Romashka Software'),
            'clear' => $this->lead('Exadel Inc'),
        ];
        $this->screen();
        $leads['unscreened'] = $this->company($this->person, ['name' => 'Unscreened Ltd']); // unchecked, never flagged

        return $leads;
    }

    /** @return list<array<string, mixed>> the rows of these leads, in list order */
    private function rowsOf(array $leads, array $query = []): array
    {
        $ids = collect($leads)->pluck('id')->all();
        $rows = $this->actingAs($this->person, 'sanctum')->getJson(self::LIST.'?'.http_build_query($query + ['per_page' => 200]))->assertOk()->json('data');

        return array_values(array_filter($rows, fn (array $r): bool => in_array($r['company']['id'], $ids, true)));
    }

    /** A lead flagged before its country was blocked keeps its possible-match record. */
    private function screenWhileNothingIsBlocked(): void
    {
        config(['outreach.blocked_countries' => []]);
        $this->screen();
        config(['outreach.blocked_countries' => ['RU', 'BY']]);
    }

    /**
     * What a person ticked: the lead and the possible-match record its row showed (here: its latest record naming
     * candidates, which is what the list shows; a lead without one gets a record id that exists nowhere).
     *
     * @return array{company_id: string, record_id: string}
     */
    private function seen(Company|string $lead): array
    {
        $id = $lead instanceof Company ? $lead->id : $lead;
        $record = AuditEntry::query()->where('entity', 'company')->where('entity_id', $id)->where('action', SanctionsStep::POSSIBLE_MATCH)
            ->whereRaw("jsonb_array_length(coalesce(payload_json->'candidates', '[]'::jsonb)) > 0")
            ->orderByDesc('created_at')->orderByDesc('id')->value('id');

        return ['company_id' => $id, 'record_id' => (string) ($record ?? Str::uuid())];
    }

    /** @param  list<Company|string|array{company_id: string, record_id?: string}>  $leads */
    private function clear(array $leads, ?User $as = null, array $extra = []): TestResponse
    {
        $items = array_map(fn ($l): array => is_array($l) ? $l : $this->seen($l), $leads);

        return $this->actingAs($as ?? $this->person, 'sanctum')->postJson(self::CLEAR, ['items' => $items, 'confirm' => true] + $extra);
    }

    // ── The list ────────────────────────────────────────────────────────────────

    public function test_the_list_shows_flagged_leads_strong_first_then_by_name(): void
    {
        $leads = $this->flagged();

        $rows = $this->rowsOf($leads);

        $this->assertSame(['Acme Holding', 'Rosoboronexport', 'Romashka Software', 'Rosoboronexport Software'], array_column(array_column($rows, 'company'), 'name'));
        $this->assertSame([true, true, false, false], array_column($rows, 'strong'));

        $exact = $rows[1];
        $this->assertSame([
            'id' => $leads['exact']->id, 'name' => 'Rosoboronexport', 'domain' => $leads['exact']->domain,
            'country_code' => 'XA', 'tier' => 'B', 'stage' => 'sanctions_review', // moved out of «Текширилди» by the screening
        ], $exact['company']);
        $this->assertContains(['kind' => 'crm', 'name' => 'rosoboronexport'], $exact['screened']);
        $this->assertSame($this->seen($leads['exact'])['record_id'], $exact['record_id'], 'the possible-match record the row shows');
        $this->assertSame(1, $exact['candidates_total']);
        $this->assertSame(self::UPDATED_AT, $exact['dataset_updated_at']);
        $this->assertNotNull($exact['flagged_at']);
        $candidate = $exact['candidates'][0];
        $this->assertSame('NK-roso', $candidate['entity_id']);
        $this->assertSame('Rosoboronexport', $candidate['name']);
        $this->assertSame(['ru'], $candidate['countries']);
        $this->assertContains('US OFAC Specially Designated Nationals (SDN) List', $candidate['datasets']);
        $this->assertSame('https://www.opensanctions.org/entities/NK-roso/', $candidate['url']);
    }

    public function test_the_list_is_paginated_with_at_most_200_per_page(): void
    {
        $this->flagged();
        $api = $this->actingAs($this->person, 'sanctum');

        $default = $api->getJson(self::LIST)->assertOk()->json('meta');
        $this->assertSame(100, $default['per_page']);
        $this->assertGreaterThanOrEqual(4, $default['total']);

        $one = $api->getJson(self::LIST.'?per_page=1&page=2')->assertOk()->json();
        $this->assertCount(1, $one['data']);
        $this->assertSame(['page' => 2, 'per_page' => 1], array_intersect_key($one['meta'], ['page' => 1, 'per_page' => 1]));

        $api->getJson(self::LIST.'?per_page=201')->assertStatus(422);
    }

    public function test_blocked_country_leads_are_not_listed(): void
    {
        $this->country('RU');
        $this->installDataset();
        $russian = $this->lead('Rosoboronexport', ['country_code' => 'RU']);
        $other = $this->lead('Rosoboronexport Software');
        $this->screenWhileNothingIsBlocked();
        $api = $this->actingAs($this->person, 'sanctum');

        $this->assertSame([$other->id], array_column(array_column($this->rowsOf([$russian, $other]), 'company'), 'id'));
        // The Sending page's panel counts the same leads it links to.
        $panel = $api->getJson('/api/advisor/outreach/sending/pipeline')->assertOk()->json('sanctions');
        $this->assertNull(collect($panel['possible'])->firstWhere('company_id', $russian->id));
        $this->assertSame($api->getJson(self::LIST)->json('meta.total'), $panel['possible_total']);
    }

    public function test_only_a_viloyat_advisor_may_review(): void
    {
        $this->flagged();

        foreach ([$this->tuman(), $this->bolinma()] as $user) {
            $this->actingAs($user, 'sanctum')->getJson(self::LIST)->assertForbidden()->assertJsonPath('reason', RuleViolation::FORBIDDEN);
            $this->clear([(string) Str::uuid()], $user)->assertForbidden()->assertJsonPath('reason', RuleViolation::FORBIDDEN);
        }
    }

    // ── Clearing ────────────────────────────────────────────────────────────────

    public function test_clear_marks_each_lead_clear_through_the_sanctions_check_as_the_person(): void
    {
        $leads = $this->flagged();

        $json = $this->clear([$leads['exact'], $leads['tokens']])->assertOk()->json();

        $this->assertSame(['cleared' => 2, 'skipped' => 0, 'error' => 0], $json['totals']);
        $this->assertSame(['cleared', 'cleared'], array_column($json['results'], 'result'));
        foreach (['exact', 'tokens'] as $key) {
            $fresh = $leads[$key]->fresh();
            $this->assertSame('clear', $fresh->sanctions_status);
            $this->assertNotNull($fresh->sanctions_checked_at);
            $this->assertSame(
                'Шубҳали мослик одам томонидан кўриб чиқилди (оммавий): мос эмас — Rosoboronexport; OpenSanctions 2026-10-01T07:47',
                $fresh->sanctions_source,
            );
            $audit = AuditEntry::query()->where('entity_id', $fresh->id)->where('action', 'company.sanctions_checked')->sole();
            $this->assertSame(['user', 'ui', $this->person->id], [$audit->actor, $audit->via, $audit->actor_user_id]);
            $this->assertSame('unchecked', $audit->payload_json['from']);
            $this->assertSame('clear', $audit->payload_json['to']);
            $this->assertTrue($audit->payload_json['bulk_review']);
            $this->assertSame(['NK-roso'], $audit->payload_json['reviewed_candidates']);
        }
        // Cleared leads leave the list.
        $this->assertSame(['Acme Holding', 'Romashka Software'], array_column(array_column($this->rowsOf($leads), 'company'), 'name'));
    }

    public function test_clear_refuses_every_lead_that_is_not_unchecked_with_a_possible_match(): void
    {
        $leads = $this->flagged();
        $hit = $this->lead('Hit Corp', ['sanctions_status' => 'hit']);
        $this->country('RU');
        $russian = $this->lead('Rosoboronexport', ['country_code' => 'RU', 'domain' => 'ru-'.uniqid().'.test']);
        $this->screenWhileNothingIsBlocked();
        $missing = (string) Str::uuid();

        $json = $this->clear([$leads['unscreened'], $leads['clear'], $hit, $russian, $missing, $leads['romashka']])->assertOk()->json();

        $byId = collect($json['results'])->keyBy('company_id');
        $this->assertSame('skipped', $byId[$leads['unscreened']->id]['result']);
        $this->assertSame('not_flagged', $byId[$leads['unscreened']->id]['reason']);
        $this->assertSame('not_unchecked', $byId[$leads['clear']->id]['reason']);
        $this->assertSame('not_unchecked', $byId[$hit->id]['reason']);
        $this->assertSame('country_blocked', $byId[$russian->id]['reason']);
        $this->assertSame('not_found', $byId[$missing]['reason']);
        $this->assertSame('cleared', $byId[$leads['romashka']->id]['result'], 'one refusal does not stop the others');
        $this->assertSame(['cleared' => 1, 'skipped' => 5, 'error' => 0], $json['totals']);

        $this->assertSame('unchecked', $leads['unscreened']->fresh()->sanctions_status);
        $this->assertSame('hit', $hit->fresh()->sanctions_status);
        $this->assertSame('unchecked', $russian->fresh()->sanctions_status);
        $this->assertFalse(AuditEntry::query()->whereIn('entity_id', [$leads['unscreened']->id, $leads['clear']->id, $hit->id, $russian->id])
            ->where('action', 'company.sanctions_checked')->where('actor', 'user')->exists());
    }

    public function test_hit_is_never_set_here(): void
    {
        $leads = $this->flagged();

        $this->clear([$leads['exact']], null, ['status' => 'hit'])->assertOk()->assertJsonPath('totals.cleared', 1);

        $this->assertSame('clear', $leads['exact']->fresh()->sanctions_status);
        $this->assertSame('verified', $leads['exact']->fresh()->stage);
        $this->assertFalse(AuditEntry::query()->where('entity_id', $leads['exact']->id)->where('action', 'company.sanctions_checked')
            ->whereRaw("payload_json->>'to' = 'hit'")->exists());
    }

    public function test_more_than_200_ids_or_no_confirmation_is_refused(): void
    {
        $leads = $this->flagged();
        $tooMany = array_map(fn (): string => (string) Str::uuid(), range(1, 201));
        $api = $this->actingAs($this->person, 'sanctum');
        $exact = $this->seen($leads['exact']);

        $this->clear($tooMany)->assertStatus(422);
        $this->clear([])->assertStatus(422);
        $api->postJson(self::CLEAR, ['items' => [$exact]])->assertStatus(422);
        $api->postJson(self::CLEAR, ['items' => [$exact], 'confirm' => false])->assertStatus(422);
        $this->clear([$exact, $exact])->assertStatus(422);
        $this->clear([['company_id' => 'not-a-uuid', 'record_id' => $exact['record_id']]])->assertStatus(422);
        $this->clear([['company_id' => $exact['company_id']]])->assertStatus(422);
        $this->clear([['company_id' => $exact['company_id'], 'record_id' => 'not-a-uuid']])->assertStatus(422);
        // Bare ids (the first version of the endpoint) say nothing about what the person saw: refused.
        $api->postJson(self::CLEAR, ['company_ids' => [$exact['company_id']], 'confirm' => true])->assertStatus(422);

        $this->assertSame('unchecked', $leads['exact']->fresh()->sanctions_status);
        $this->assertSame(200, SanctionsReview::BULK_MAX);
    }

    public function test_the_mcp_server_has_no_bulk_clearing_tool_and_keeps_mark_sanctions(): void
    {
        $property = (new ReflectionClass(OutreachServer::class))->getProperty('tools');
        $tools = $property->getDefaultValue();

        foreach ($tools as $tool) {
            $this->assertDoesNotMatchRegularExpression('/Review|Bulk|Clear/i', class_basename($tool));
        }
        $this->assertContains('MarkSanctions', array_map('class_basename', $tools));
    }

    public function test_a_possible_match_record_without_candidates_alone_does_not_make_a_lead_clearable(): void
    {
        $lead = $this->company($this->person, ['name' => 'Held Only Ltd']);
        app(AuditLogger::class)->log(
            Actor::system(), SanctionsStep::POSSIBLE_MATCH, 'company', $lead->id,
            ['dataset' => 'v', 'screened' => [['kind' => 'crm', 'name' => 'held only']], 'candidates' => [], 'candidates_total' => 0, 'held' => 'x'],
        );

        $this->clear([$lead])->assertOk()->assertJsonPath('results.0.reason', 'not_flagged');
        $this->assertSame('unchecked', $lead->fresh()->sanctions_status);
    }

    /**
     * Compliance fix round, finding 1: the clear acts on what the person saw. A screening that names new candidates
     * between the list and the clear (here one equal to the lead's name, so the lead turns strong) skips the lead as
     * `changed`; the reloaded list shows the new record, and clearing that one audits the candidates it named.
     */
    public function test_a_screening_that_lands_between_the_list_and_the_clear_skips_the_lead_as_changed(): void
    {
        $this->installDataset();
        $lead = $this->lead('Rosoboronexport Software');
        $this->screen();
        [$before] = $this->rowsOf([$lead]);
        $this->assertFalse($before['strong']);
        $this->assertSame(['NK-roso'], array_column($before['candidates'], 'entity_id'));

        // The 03:00 refresh brings a listing equal to the lead's name; the next pipeline run screens it again.
        $later = $this->now->copy()->addDay();
        $this->installDataset([...$this->sanctionedRows(), ['id' => 'NK-rososoft', 'name' => 'Rosoboronexport Software']], '20261002060000-new', '2026-10-02T06:00:00', $later);
        $this->travelTo($later);
        $this->assertSame(1, $this->screen()['possible']);

        // The reviewer confirms on the stale page.
        $json = $this->clear([['company_id' => $lead->id, 'record_id' => $before['record_id']]])->assertOk()->json();

        $this->assertSame(['cleared' => 0, 'skipped' => 1, 'error' => 0], $json['totals']);
        $this->assertSame('changed', $json['results'][0]['reason']);
        $this->assertSame('Текширув янгиланган — қайта кўриб чиқинг', $json['results'][0]['message']);
        $this->assertSame('unchecked', $lead->fresh()->sanctions_status);
        $this->assertFalse(AuditEntry::query()->where('entity_id', $lead->id)->where('action', 'company.sanctions_checked')->exists());

        // Reloaded, the row shows the new record: strong, both candidates. Cleared, the audit names what was shown.
        [$after] = $this->rowsOf([$lead]);
        $this->assertNotSame($before['record_id'], $after['record_id']);
        $this->assertTrue($after['strong']);
        $this->clear([['company_id' => $lead->id, 'record_id' => $after['record_id']]])->assertOk()->assertJsonPath('totals.cleared', 1);
        $audit = AuditEntry::query()->where('entity_id', $lead->id)->where('action', 'company.sanctions_checked')->sole();
        $this->assertEqualsCanonicalizing(['NK-roso', 'NK-rososoft'], $audit->payload_json['reviewed_candidates']);
        $this->assertSame($after['record_id'], $audit->payload_json['reviewed_record']);
    }

    /**
     * A later screening that finds no candidate (a `held` record) leaves the list showing the record that named them,
     * so the person decides on the latest candidates known: that is no change.
     */
    public function test_a_later_held_screening_does_not_make_the_shown_record_stale(): void
    {
        $all = [...$this->sanctionedRows(), ...$this->realStyleRows()]; // one listing less stays under the 10% drop guard
        $this->installDataset($all);
        $lead = $this->lead('Rosoboronexport Software');
        $this->screen();
        [$row] = $this->rowsOf([$lead]);

        $withoutIt = array_values(array_filter($all, fn (array $r): bool => $r['id'] !== 'NK-roso'));
        $later = $this->now->copy()->addDay();
        $this->installDataset($withoutIt, '20261002060000-held', '2026-10-02T06:00:00', $later);
        $this->travelTo($later);
        $this->screen();
        $latest = AuditEntry::query()->where('entity_id', $lead->id)->where('action', SanctionsStep::POSSIBLE_MATCH)
            ->orderByDesc('created_at')->orderByDesc('id')->first();
        $this->assertSame([], $latest->payload_json['candidates'], 'the latest record is held');

        $this->assertSame($row['record_id'], $this->rowsOf([$lead])[0]['record_id']);
        $this->clear([['company_id' => $lead->id, 'record_id' => $row['record_id']]])->assertOk()->assertJsonPath('totals.cleared', 1);
        $this->assertSame('clear', $lead->fresh()->sanctions_status);
    }

    public function test_a_record_id_of_another_lead_is_refused_as_changed(): void
    {
        $leads = $this->flagged();

        $json = $this->clear([['company_id' => $leads['tokens']->id, 'record_id' => $this->seen($leads['exact'])['record_id']]])->assertOk()->json();

        $this->assertSame('changed', $json['results'][0]['reason']);
        $this->assertSame('unchecked', $leads['tokens']->fresh()->sanctions_status);
    }
}
