<?php

declare(strict_types=1);

namespace Tests\Feature\Advisor\Outreach;

use App\Domains\Advisor\Outreach\Mcp\OutreachServer;
use App\Domains\Advisor\Outreach\Models\AuditEntry;
use App\Domains\Advisor\Outreach\Models\Company;
use App\Domains\Advisor\Outreach\Models\McpToken;
use App\Domains\Advisor\Outreach\Models\Message;
use App\Domains\Advisor\Outreach\Models\Reply;
use App\Domains\Advisor\Outreach\Models\Sender;
use App\Domains\Advisor\Outreach\Services\ApprovalService;
use App\Domains\Advisor\Outreach\Services\Letters\LetterTemplates;
use App\Domains\Advisor\Outreach\Services\McpTokenService;
use App\Domains\Advisor\Outreach\Services\Pipeline\PipelineQueries;
use App\Domains\Advisor\Outreach\Services\ReplyService;
use App\Domains\Advisor\Outreach\Services\Sending\GuardDecision;
use App\Domains\Advisor\Outreach\Services\Sending\SendDispatcher;
use App\Domains\Advisor\Outreach\Services\Sending\SendGuard;
use App\Domains\Advisor\Outreach\Services\SeriesService;
use App\Domains\Advisor\Outreach\Services\StageMachine;
use App\Domains\Advisor\Outreach\Services\Tidy\ContactsTidy;
use App\Domains\Advisor\Outreach\Support\Actor;
use App\Domains\Advisor\Outreach\Support\BlockedCountries;
use App\Domains\Advisor\Outreach\Support\RuleViolation;
use App\Domains\Advisor\Outreach\Support\Stage;
use App\Models\User;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Laravel\Mcp\Server\Attributes\Instructions;
use ReflectionClass;

/**
 * Owner decision 2026-10-02: companies of blocked countries (outreach.blocked_countries, default RU,BY) are never
 * written to. They are refused on create and update, skipped by the pipeline, refused by drafting, approval and the
 * sender, and archived as closed_restricted («Чекланган давлат») by outreach:archive-blocked-countries.
 *
 * Each test blocks an isolated country of its own, so the dev database's leads never count.
 */
class BlockedCountriesTest extends OutreachTestCase
{
    private const BASE = '/api/advisor/outreach';

    private User $owner;

    private string $blocked;

    protected function setUp(): void
    {
        parent::setUp();
        $this->owner = $this->viloyat();
        $this->blocked = $this->isolatedCountry()->code;
        config(['outreach.blocked_countries' => [$this->blocked]]);
    }

    /** @param  array<string, mixed>  $attrs */
    private function blockedLead(array $attrs = []): Company
    {
        return $this->company($this->owner, $attrs + ['country_code' => $this->blocked, 'tier' => 'B']);
    }

    private function refusal(callable $fn): RuleViolation
    {
        try {
            $fn();
        } catch (RuleViolation $e) {
            return $e;
        }
        $this->fail('Expected RuleViolation');
    }

    // ── The setting ─────────────────────────────────────────────────────────────

    public function test_the_setting_defaults_to_russia_and_belarus_and_is_upper_cased_and_trimmed(): void
    {
        $read = function (?string $value): array {
            $keys = ['OUTREACH_BLOCKED_COUNTRIES'];
            foreach ($keys as $key) {
                if ($value === null) {
                    unset($_ENV[$key], $_SERVER[$key]);
                    putenv($key);
                } else {
                    $_ENV[$key] = $_SERVER[$key] = $value;
                    putenv("{$key}={$value}");
                }
            }
            try {
                return (require config_path('outreach.php'))['blocked_countries'];
            } finally {
                unset($_ENV['OUTREACH_BLOCKED_COUNTRIES'], $_SERVER['OUTREACH_BLOCKED_COUNTRIES']);
                putenv('OUTREACH_BLOCKED_COUNTRIES');
            }
        };

        $this->assertSame(['RU', 'BY'], $read(null));
        $this->assertSame(['RU', 'BY', 'KZ'], $read(' ru , by,KZ ,, '));
        $this->assertSame([], $read(''));
    }

    public function test_blocked_countries_answers_case_insensitively_and_names_the_country_in_its_refusal(): void
    {
        config(['outreach.blocked_countries' => ['RU', 'BY']]);

        $this->assertSame(['RU', 'BY'], BlockedCountries::all());
        $this->assertTrue(BlockedCountries::blocks('RU'));
        $this->assertTrue(BlockedCountries::blocks('by'));
        $this->assertFalse(BlockedCountries::blocks('DE'));
        $this->assertFalse(BlockedCountries::blocks(null));
        $this->assertSame('Бу давлат компаниялари билан ишланмайди (санкция хавфи): RU', BlockedCountries::refusal('ru'));
    }

    // ── 1. Company create and update ────────────────────────────────────────────

    public function test_the_ui_refuses_to_create_a_company_of_a_blocked_country(): void
    {
        $domain = 'blocked-'.Str::lower(Str::random(6)).'.test';

        $this->actingAs($this->owner, 'sanctum')
            ->postJson(self::BASE.'/companies', ['name' => 'Blocked Co', 'domain' => $domain, 'country_code' => strtolower($this->blocked)])
            ->assertStatus(422)
            ->assertJsonPath('reason', RuleViolation::COUNTRY_BLOCKED)
            ->assertJsonPath('message', 'Бу давлат компаниялари билан ишланмайди (санкция хавфи): '.$this->blocked);

        $this->assertFalse(Company::query()->where('domain', $domain)->exists());
    }

    public function test_an_update_cannot_move_a_company_into_a_blocked_country_but_can_move_it_out(): void
    {
        $allowed = $this->company($this->owner, ['country_code' => $this->country()->code]);
        $api = $this->actingAs($this->owner, 'sanctum');

        $api->postJson(self::BASE.'/companies', ['name' => $allowed->name, 'domain' => $allowed->domain, 'country_code' => $this->blocked])
            ->assertStatus(422)->assertJsonPath('reason', RuleViolation::COUNTRY_BLOCKED);
        $this->assertSame('XA', $allowed->fresh()->country_code);

        // A company recorded under the wrong country is corrected to an allowed one.
        $wrong = $this->blockedLead();
        $api->postJson(self::BASE.'/companies', ['name' => $wrong->name, 'domain' => $wrong->domain, 'country_code' => 'XA'])->assertOk();
        $this->assertSame('XA', $wrong->fresh()->country_code);
    }

    /**
     * Compliance fix round, finding 2: moving a lead out of a blocked country is a correction only a viloyat advisor
     * makes in the web UI, audited; MCP and district advisors get the blocked-country refusal.
     */
    public function test_only_a_viloyat_advisor_in_the_ui_moves_a_lead_out_of_a_blocked_country(): void
    {
        $tuman = $this->tuman();
        $lead = $this->blockedLead(['owner_user_id' => $tuman->id, 'stage' => Stage::CLOSED_RESTRICTED]);
        $payload = ['name' => $lead->name, 'domain' => $lead->domain, 'country_code' => 'XA'];

        // MCP (Claude for the viloyat token owner) is refused.
        $issued = app(McpTokenService::class)->issue(Actor::ui($this->owner), 'test');
        RateLimiter::clear('outreach-mcp-w:'.$this->owner->id);
        RateLimiter::clear('outreach-mcp-d:'.$this->owner->id.':'.now()->toDateString());
        $mcp = $this->mcpResult($this->mcp($issued['plain_text'], 'upsert_company', $payload));
        $this->assertTrue($mcp['error']);
        $this->assertSame(RuleViolation::COUNTRY_BLOCKED, $mcp['data']['reason']);
        $this->assertSame(BlockedCountries::refusal($this->blocked), $mcp['data']['message']);

        // The district advisor who owns the lead is refused in the UI too.
        $this->actingAs($tuman, 'sanctum')->postJson(self::BASE.'/companies', $payload)
            ->assertStatus(422)->assertJsonPath('reason', RuleViolation::COUNTRY_BLOCKED);
        $this->assertSame($this->blocked, $lead->fresh()->country_code);
        $this->assertFalse(AuditEntry::query()->where('entity_id', $lead->id)->where('action', 'company.country_corrected')->exists());

        // A viloyat advisor corrects it in the UI; the correction is audited as that person.
        $this->actingAs($this->owner, 'sanctum')->postJson(self::BASE.'/companies', $payload)->assertOk();
        $this->assertSame('XA', $lead->fresh()->country_code);
        $audit = AuditEntry::query()->where('entity_id', $lead->id)->where('action', 'company.country_corrected')->sole();
        $this->assertSame(['user', 'ui', $this->owner->id], [$audit->actor, $audit->via, $audit->actor_user_id]);
        $this->assertEquals(['from' => $this->blocked, 'to' => 'XA', 'reason' => 'blocked_country_corrected'], $audit->payload_json);
    }

    public function test_mcp_create_company_refuses_a_blocked_country(): void
    {
        $issued = app(McpTokenService::class)->issue(Actor::ui($this->owner), 'test');
        RateLimiter::clear('outreach-mcp-w:'.$this->owner->id);
        RateLimiter::clear('outreach-mcp-d:'.$this->owner->id.':'.now()->toDateString());
        $call = fn (string $tool, array $args): array => $this->mcpResult($this->mcp($issued['plain_text'], $tool, $args));
        $domain = 'mcp-blocked-'.Str::lower(Str::random(6)).'.test';

        $one = $call('upsert_company', ['name' => 'Blocked One', 'domain' => $domain, 'country_code' => $this->blocked]);
        $bulk = $call('upsert_companies', ['items' => [
            ['name' => 'Blocked Two', 'domain' => 'two-'.$domain, 'country_code' => $this->blocked],
            ['name' => 'Allowed', 'domain' => 'ok-'.$domain, 'country_code' => $this->country()->code],
        ]]);

        $this->assertTrue($one['error']);
        $this->assertSame(RuleViolation::COUNTRY_BLOCKED, $one['data']['reason']);
        $this->assertSame([false, true], array_column($bulk['data']['results'], 'ok'));
        $this->assertSame(RuleViolation::COUNTRY_BLOCKED, $bulk['data']['results'][0]['reason']);
        $this->assertFalse(Company::query()->whereIn('domain', [$domain, 'two-'.$domain])->exists());
        $this->assertNotNull(McpToken::query()->where('user_id', $this->owner->id)->first());

        // list_countries, where every hunting run starts, flags the blocked country.
        $countries = collect($call('list_countries', [])['data']['countries'])->keyBy('code');
        $this->assertTrue($countries[$this->blocked]['blocked']);
        $this->assertFalse($countries['XA']['blocked']);
    }

    // ── 2. Pipeline selections ──────────────────────────────────────────────────

    public function test_the_pipeline_selections_and_the_nightly_tidy_skip_blocked_countries(): void
    {
        // Independent of the committed template approvals (the owner re-approves edited texts separately).
        config(['outreach.pipeline.approved_templates' => ['en' => LetterTemplates::fingerprint('en')]]);
        $q = app(PipelineQueries::class);
        $allowedCountry = $this->country()->code;
        $pair = function (array $attrs, ?callable $prepare = null) use ($allowedCountry): array {
            $out = [];
            foreach (['allowed' => $allowedCountry, 'blocked' => $this->blocked] as $key => $code) {
                $lead = $this->company($this->owner, $attrs + ['country_code' => $code, 'tier' => 'B']);
                if ($prepare !== null) {
                    $prepare($lead);
                }
                $out[$key] = $lead->id;
            }

            return $out;
        };
        $facts = fn (Company $c) => $c->forceFill(['facts' => ['status' => 'ok', 'brand_name' => '', 'domain' => $c->domain, 'what_they_do' => 'Software.', 'facts' => []]])->save();

        $verify = $pair(['stage' => Stage::FOUND], fn (Company $c) => $this->contact($c));
        $toFacts = $pair(['stage' => Stage::VERIFIED], fn (Company $c) => $this->contact($c));
        $screen = $pair(['stage' => Stage::VERIFIED], function (Company $c) use ($facts): void {
            $facts($c);
            $this->contact($c);
        });
        $draft = $pair(['stage' => Stage::VERIFIED, 'sanctions_status' => 'clear'], function (Company $c) use ($facts): void {
            $facts($c);
            $this->contact($c);
        });
        $tidy = $pair(['stage' => Stage::FOUND, 'stage_changed_at' => now()->subDays(5)]);

        $selections = [
            'verify' => [$q->toVerify(), $verify],
            'facts' => [$q->toFacts(), $toFacts],
            'sanctions' => [$q->toScreen('v-test'), $screen],
            'waiting sanctions' => [$q->waitingSanctions(), $screen],
            'draft' => [$q->toDraft(), $draft],
            'tidy' => [app(ContactsTidy::class)->eligible(Carbon::now()), $tidy],
        ];
        foreach ($selections as $name => [$query, $ids]) {
            $found = (clone $query)->whereKey(array_values($ids))->pluck('id')->map(fn ($id): string => (string) $id)->all();
            $this->assertSame([$ids['allowed']], $found, $name);
        }
    }

    // ── 3. Drafting, approval and sending ───────────────────────────────────────

    public function test_drafting_a_series_is_refused_for_a_blocked_country(): void
    {
        $contact = $this->contact($this->blockedLead(['stage' => Stage::VERIFIED, 'sanctions_status' => 'clear']), ['language' => 'en']);

        $e = $this->refusal(fn () => app(SeriesService::class)->create(Actor::ui($this->owner), [
            'contact_id' => $contact->id, 'language' => 'en',
            'steps' => [['subject' => 'A delivery centre in Khorezm', 'body' => 'Dear Jane, a letter about a delivery centre in Khorezm.']],
        ]));

        $this->assertSame(RuleViolation::NOT_DRAFTABLE, $e->reason);
        $this->assertSame('country_blocked', $e->context['check']);
        $this->assertSame(BlockedCountries::refusal($this->blocked), $e->getMessage());
        $this->assertSame(0, Message::query()->where('contact_id', $contact->id)->count());
    }

    public function test_approval_is_refused_for_a_blocked_country(): void
    {
        $draft = $this->draft($this->contact($this->blockedLead(['stage' => Stage::AWAITING_APPROVAL, 'sanctions_status' => 'clear'])));

        $e = $this->refusal(fn () => app(ApprovalService::class)->approve(Actor::ui($this->viloyat()), $draft->id, $draft->body_hash));

        $this->assertSame(RuleViolation::NOT_APPROVABLE, $e->reason);
        $this->assertSame('country_blocked', $e->context['check']);
        $this->assertSame(Message::DRAFT, $draft->fresh()->status);
    }

    public function test_the_approval_queue_shows_a_blocked_country_letter_as_blocked(): void
    {
        Message::query()->whereIn('status', [Message::DRAFT, Message::APPROVED, Message::SENDING])->update(['status' => Message::CANCELLED]);
        $draft = $this->draft($this->contact($this->blockedLead(['stage' => Stage::AWAITING_APPROVAL, 'sanctions_status' => 'clear'])));

        $blocked = $this->actingAs($this->viloyat(), 'sanctum')->getJson(self::BASE.'/approvals?view=blocked')->assertOk()->json('data');

        $this->assertSame('country_blocked', collect($blocked)->firstWhere('id', $draft->id)['check'] ?? null);
        $this->assertSame([], $this->actingAs($this->viloyat(), 'sanctum')->getJson(self::BASE.'/approvals?view=today')->json('data'));
    }

    public function test_send_guard_cancels_and_the_dispatcher_sends_nothing_to_a_blocked_country(): void
    {
        Sender::query()->update(['active' => false]);
        Message::query()->whereIn('status', [Message::APPROVED, Message::SENDING])->update(['status' => Message::DRAFT]);
        config([
            'mail.mailers.outreach' => ['transport' => 'array'],
            'outreach.send.mode' => 'live',
            'outreach.send.always_open' => true,
            'outreach.send.identity' => ['name' => 'Test Sender', 'title' => 'Advisor', 'organization' => 'Khorezm Regional Government', 'address' => 'Urgench'],
            'outreach.send.spacing_min' => 0,
            'outreach.send.spacing_max' => 0,
        ]);
        Sender::query()->create([
            'email' => 'team'.Str::random(5).'@invest.test', 'mailer' => 'outreach', 'display_name' => 'Test',
            'warmup_started_on' => now()->subDays(60)->toDateString(), 'daily_cap_max' => 40,
        ]);
        $letter = $this->draft($this->contact($this->blockedLead(['stage' => Stage::AWAITING_APPROVAL, 'sanctions_status' => 'clear'])), ['series_id' => (string) Str::uuid()]);
        $letter->forceFill(['status' => Message::APPROVED, 'approved_by_user_id' => $this->viloyat()->id, 'approved_at' => now()])->save();

        $decision = app(SendGuard::class)->check($letter->fresh(['contact.company.country']));
        $this->assertSame([GuardDecision::CANCEL, 'country_blocked'], [$decision->action, $decision->reason]);

        app(SendDispatcher::class)->run(Carbon::now());

        $this->assertSame(0, app('mail.manager')->mailer('outreach')->getSymfonyTransport()->messages()->count());
        $this->assertSame([Message::CANCELLED, 'country_blocked'], [$letter->fresh()->status, $letter->fresh()->last_error]);
    }

    // ── The closed_restricted stage ─────────────────────────────────────────────

    public function test_closed_restricted_is_a_closed_stage_entered_only_by_the_system_from_an_open_stage(): void
    {
        $this->assertContains(Stage::CLOSED_RESTRICTED, Stage::CLOSED);
        $this->assertContains(Stage::CLOSED_RESTRICTED, Stage::all());
        $this->assertTrue(Stage::isClosed(Stage::CLOSED_RESTRICTED));
        foreach (Stage::OPEN as $open) {
            $this->assertTrue(Stage::allows($open, Stage::CLOSED_RESTRICTED, Stage::VIA_SYSTEM), $open);
            $this->assertFalse(Stage::allows($open, Stage::CLOSED_RESTRICTED, Stage::VIA_UI), $open);
            $this->assertFalse(Stage::allows($open, Stage::CLOSED_RESTRICTED, Stage::VIA_MCP), $open);
        }
        foreach (array_diff(Stage::CLOSED, [Stage::CLOSED_RESTRICTED]) as $closed) {
            $this->assertFalse(Stage::allows($closed, Stage::CLOSED_RESTRICTED, Stage::VIA_SYSTEM), $closed);
        }
        $this->assertSame([Stage::FOUND, Stage::BLOCKED_SANCTIONS], Stage::nextFor(Stage::CLOSED_RESTRICTED, Stage::VIA_UI));
        $this->assertSame([Stage::BLOCKED_SANCTIONS], Stage::nextFor(Stage::CLOSED_RESTRICTED, Stage::VIA_MCP));
        $this->assertFalse(Stage::allows(Stage::CLOSED_RESTRICTED, Stage::CLOSED_UNSUBSCRIBED, Stage::VIA_SYSTEM));
    }

    public function test_a_restricted_lead_is_not_reopened_while_its_country_is_blocked(): void
    {
        $lead = $this->blockedLead(['stage' => Stage::CLOSED_RESTRICTED]);
        $stages = app(StageMachine::class);

        $e = $this->refusal(fn () => $stages->move(Actor::ui($this->owner), $lead->id, Stage::FOUND));
        $this->assertSame(RuleViolation::COUNTRY_BLOCKED, $e->reason);
        $this->assertSame(Stage::CLOSED_RESTRICTED, $lead->fresh()->stage);

        // The card offers no reopen while the country is blocked.
        $card = $this->actingAs($this->owner, 'sanctum')->getJson(self::BASE.'/companies/'.$lead->id)->assertOk()->json('company');
        $this->assertSame([Stage::BLOCKED_SANCTIONS], $card['next_stages']);

        // Once the country is no longer blocked, a person may reopen it.
        config(['outreach.blocked_countries' => []]);
        $this->assertSame(Stage::FOUND, $stages->move(Actor::ui($this->owner), $lead->id, Stage::FOUND)->stage);
    }

    public function test_mcp_and_people_cannot_move_a_lead_to_closed_restricted(): void
    {
        $lead = $this->blockedLead(['stage' => Stage::VERIFIED]);
        $stages = app(StageMachine::class);

        foreach ([Actor::ui($this->owner), Actor::mcp($this->owner, '00000000-0000-0000-0000-0000000000aa')] as $actor) {
            $this->assertSame(RuleViolation::TRANSITION_NOT_ALLOWED, $this->refusal(fn () => $stages->move($actor, $lead->id, Stage::CLOSED_RESTRICTED))->reason);
        }
        $this->assertSame(Stage::VERIFIED, $lead->fresh()->stage);
    }

    public function test_the_board_has_a_closed_restricted_column(): void
    {
        $lead = $this->blockedLead(['stage' => Stage::CLOSED_RESTRICTED]);

        $columns = collect($this->actingAs($this->owner, 'sanctum')->getJson(self::BASE.'/companies/board?country='.$this->blocked)->assertOk()->json('columns'))->keyBy('stage');

        $this->assertSame(1, $columns[Stage::CLOSED_RESTRICTED]['count']);
        $this->assertSame($lead->id, $columns[Stage::CLOSED_RESTRICTED]['items'][0]['id']);
        // The stage breakdown of the statistics counts it too.
        $byStage = $this->actingAs($this->owner, 'sanctum')->getJson(self::BASE.'/stats/daily?days=1')->assertOk()->json('by_stage');
        $this->assertGreaterThanOrEqual(1, $byStage[Stage::CLOSED_RESTRICTED]);
    }

    // ── The archive command ─────────────────────────────────────────────────────

    /** @return array<string, Company> one lead per stage the command meets, plus leads it must leave alone */
    private function archiveFixture(): array
    {
        $leads = [];
        foreach ([Stage::FOUND, Stage::VERIFIED, Stage::AWAITING_APPROVAL, Stage::SENT, Stage::REPLIED, Stage::CLOSED_NO_CONTACT, Stage::CLOSED_DECLINED] as $stage) {
            $leads[$stage] = $this->blockedLead(['stage' => $stage]);
        }
        $leads['allowed'] = $this->company($this->owner, ['stage' => Stage::SENT, 'country_code' => $this->country()->code]);

        return $leads;
    }

    public function test_the_dry_run_prints_counts_per_country_and_stage_and_changes_nothing(): void
    {
        $leads = $this->archiveFixture();
        $before = AuditEntry::query()->count();

        $this->artisan('outreach:archive-blocked-countries', ['--dry-run' => true])
            ->expectsOutputToContain('Dry run')
            ->expectsOutputToContain("{$this->blocked} awaiting_approval: 1")
            ->expectsOutputToContain("{$this->blocked} replied: 1")
            ->expectsOutputToContain('5 leads would move to closed_restricted')
            ->assertSuccessful();

        foreach ($leads as $stage => $lead) {
            $this->assertSame($stage === 'allowed' ? Stage::SENT : $stage, $lead->fresh()->stage);
        }
        $this->assertSame($before, AuditEntry::query()->count());
    }

    public function test_the_command_archives_every_open_lead_of_a_blocked_country_and_stops_its_series(): void
    {
        $leads = $this->archiveFixture();
        $contact = $this->contact($leads[Stage::SENT]);
        $seriesId = (string) Str::uuid();
        $sent = $this->draft($contact, ['series_id' => $seriesId, 'sequence_step' => 1, 'status' => Message::SENT, 'sent_at' => now()->subDays(2)]);
        $scheduled = $this->draft($contact, ['series_id' => $seriesId, 'sequence_step' => 2, 'status' => Message::APPROVED, 'scheduled_for' => now()->addDays(2)]);
        $scheduled->forceFill(['approved_by_user_id' => $this->viloyat()->id, 'approved_at' => now()])->save();
        $pending = $this->draft($contact, ['series_id' => $seriesId, 'sequence_step' => 3]);
        $allowedDraft = $this->draft($this->contact($leads['allowed']));

        $this->artisan('outreach:archive-blocked-countries')
            ->expectsOutputToContain('Archived 5 leads')
            ->assertSuccessful();

        foreach ([Stage::FOUND, Stage::VERIFIED, Stage::AWAITING_APPROVAL, Stage::SENT, Stage::REPLIED] as $stage) {
            $this->assertSame(Stage::CLOSED_RESTRICTED, $leads[$stage]->fresh()->stage, $stage);
            $audit = AuditEntry::query()->where('entity_id', $leads[$stage]->id)->where('action', 'company.stage_changed')->sole();
            $this->assertSame(['system', 'system'], [$audit->actor, $audit->via]);
            $this->assertEquals(['from' => $stage, 'to' => Stage::CLOSED_RESTRICTED, 'reason' => 'country_blocked'], $audit->payload_json);
        }
        $this->assertSame(Stage::CLOSED_NO_CONTACT, $leads[Stage::CLOSED_NO_CONTACT]->fresh()->stage);
        $this->assertSame(Stage::CLOSED_DECLINED, $leads[Stage::CLOSED_DECLINED]->fresh()->stage);
        $this->assertSame(Stage::SENT, $leads['allowed']->fresh()->stage);

        // The series stops: every letter not sent yet is cancelled, the sent one stays.
        $this->assertSame(Message::SENT, $sent->fresh()->status);
        $this->assertSame(Message::CANCELLED, $scheduled->fresh()->status);
        $this->assertSame(Message::CANCELLED, $pending->fresh()->status);
        $this->assertSame(Message::DRAFT, $allowedDraft->fresh()->status);
        $cancelled = AuditEntry::query()->where('entity_id', $leads[Stage::SENT]->id)->where('action', 'messages.cancelled')->sole();
        $this->assertSame('system', $cancelled->actor);
        $this->assertEquals(['count' => 2, 'reason' => 'country_blocked'], $cancelled->payload_json);

        // A second run finds nothing.
        $this->artisan('outreach:archive-blocked-countries')->expectsOutputToContain('Archived 0 leads')->assertSuccessful();
    }

    public function test_replies_to_a_restricted_lead_are_still_read_and_classified(): void
    {
        $lead = $this->blockedLead(['stage' => Stage::SENT]);
        $contact = $this->contact($lead);
        $letter = $this->draft($contact, ['status' => Message::SENT, 'sent_at' => now()->subDay()]);
        $this->artisan('outreach:archive-blocked-countries')->assertSuccessful();
        $reply = Reply::query()->create([
            'message_id' => $letter->id, 'company_id' => $lead->id, 'contact_id' => $contact->id, 'kind' => 'reply',
            'from_email' => $contact->email, 'received_at' => now(), 'subject' => 'Re: Khorezm', 'body_text' => 'Interested.',
            'imap_message_id' => '<'.Str::uuid().'@mail.test>',
        ]);

        $result = app(ReplyService::class)->classify(Actor::ui($this->owner), $reply->id, 'interested');

        $this->assertTrue($result['changed']);
        $this->assertSame(Stage::CLOSED_RESTRICTED, $lead->fresh()->stage);
        $this->assertSame(Message::SENT, $letter->fresh()->status);
    }

    public function test_a_decline_still_stops_the_series_through_the_shared_code(): void
    {
        $lead = $this->company($this->owner, ['stage' => Stage::SENT, 'tier' => 'B']);
        $contact = $this->contact($lead);
        $letter = $this->draft($contact, ['status' => Message::SENT, 'sent_at' => now()->subDay(), 'series_id' => $series = (string) Str::uuid()]);
        $next = $this->draft($contact, ['series_id' => $series, 'sequence_step' => 2]);
        $reply = Reply::query()->create([
            'message_id' => $letter->id, 'company_id' => $lead->id, 'contact_id' => $contact->id, 'kind' => 'reply',
            'from_email' => $contact->email, 'received_at' => now(), 'subject' => 'Re', 'body_text' => 'No thanks.',
            'imap_message_id' => '<'.Str::uuid().'@mail.test>',
        ]);

        $effects = app(ReplyService::class)->classify(Actor::ui($this->owner), $reply->id, 'declined')['effects'];

        $this->assertContains('cancelled_messages:1', $effects);
        $this->assertSame(Message::CANCELLED, $next->fresh()->status);
        $this->assertEquals(['count' => 1, 'reason' => 'reply_declined'], AuditEntry::query()->where('entity_id', $lead->id)->where('action', 'messages.cancelled')->sole()->payload_json);
    }

    public function test_the_archive_runs_daily_at_ten_past_one_in_tashkent(): void
    {
        $event = collect(app(Schedule::class)->events())
            ->first(fn ($e) => str_contains((string) $e->command, 'outreach:archive-blocked-countries'));

        $this->assertNotNull($event);
        $this->assertSame('10 1 * * *', $event->expression);
        $this->assertSame('Asia/Tashkent', $event->timezone);
    }

    public function test_the_mcp_instructions_say_blocked_countries_are_not_accepted(): void
    {
        $instructions = (new ReflectionClass(OutreachServer::class))->getAttributes(Instructions::class)[0]->newInstance()->value;

        $this->assertStringContainsString('country_blocked', $instructions);
        $this->assertStringContainsString('Russia', $instructions);
    }

    private function mcp(string $token, string $tool, array $args): TestResponse
    {
        return $this->withHeaders(['Authorization' => 'Bearer '.$token, 'Accept' => 'application/json, text/event-stream'])
            ->postJson('/api/mcp/outreach', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => ['name' => $tool, 'arguments' => $args]]);
    }

    /** @return array{error: bool, data: array<string, mixed>} */
    private function mcpResult(TestResponse $response): array
    {
        $result = $response->assertOk()->json('result');
        $text = $result['content'][0]['text'] ?? '';

        return ['error' => (bool) ($result['isError'] ?? false), 'data' => json_decode($text, true) ?? ['raw' => $text]];
    }
}
