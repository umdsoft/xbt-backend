<?php

declare(strict_types=1);

namespace Tests\Feature\Advisor\Outreach\Tidy;

use App\Domains\Advisor\Outreach\Models\AuditEntry;
use App\Domains\Advisor\Outreach\Models\Company;
use App\Domains\Advisor\Outreach\Services\Pipeline\HostResolver;
use App\Domains\Advisor\Outreach\Services\StageMachine;
use App\Domains\Advisor\Outreach\Services\Tidy\ContactsTidy;
use App\Domains\Advisor\Outreach\Support\Actor;
use App\Domains\Advisor\Outreach\Support\Stage;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Mockery;
use Tests\Feature\Advisor\Outreach\OutreachTestCase;

/** Brief 2026-09-30 §3: outreach:contacts-tidy, every day at 01:00 Tashkent time. */
class ContactsTidyCommandTest extends OutreachTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        // The dev database has leads of its own: park them in the far future, so no clock travel of a test makes
        // them old enough for the tidy (rolled back after the test).
        $future = (new Company)->fromDateTime(Carbon::parse('2100-01-01'));
        Company::query()->where('stage', Stage::FOUND)->update(['created_at' => $future, 'stage_changed_at' => $future]);
        $this->app->instance(HostResolver::class, new class extends HostResolver
        {
            public function resolve(string $host): array
            {
                return ['93.184.216.34'];
            }
        });
        Http::fake(['*' => Http::response('', 404)]);
    }

    private function oldLead(): Company
    {
        $company = $this->company($this->viloyat(), ['domain' => 'cmd-'.Str::lower(Str::random(8)).'.test']);
        $company->forceFill(['created_at' => now()->subDays(5), 'stage_changed_at' => now()->subDays(5)])->save();

        return $company;
    }

    public function test_it_is_scheduled_daily_at_one_in_tashkent_without_overlapping(): void
    {
        $events = collect(app(Schedule::class)->events())
            ->filter(fn (Event $e): bool => str_contains((string) $e->command, 'outreach:contacts-tidy'));

        $this->assertCount(1, $events);
        $event = $events->first();
        $this->assertSame('0 1 * * *', $event->expression);
        $this->assertSame('Asia/Tashkent', $event->timezone);
        $this->assertTrue($event->withoutOverlapping);
    }

    public function test_it_does_nothing_while_disabled(): void
    {
        config(['outreach.tidy.enabled' => false]);
        $lead = $this->oldLead();

        $this->artisan('outreach:contacts-tidy')->expectsOutputToContain('Contacts tidy is off')->assertSuccessful();

        $this->assertSame(Stage::FOUND, $lead->fresh()->stage);
        Http::assertNothingSent();
    }

    public function test_a_run_prints_and_logs_its_summary(): void
    {
        config(['outreach.tidy.enabled' => true]);
        $lead = $this->oldLead();
        Log::spy();

        $this->artisan('outreach:contacts-tidy')
            ->expectsOutputToContain('emails found 0; archived 1 (no_email_on_site 0, no_site 1, site_moved 0, site_unreachable 0, site_blocked 0, no_dns 0); unreachable 0; blocked 0; no dns 0; skipped 0; failed 0; stopped: no')
            ->assertSuccessful();

        $this->assertSame(Stage::CLOSED_NO_CONTACT, $lead->fresh()->stage);
        Log::shouldHaveReceived('info')->with('outreach.tidy.finished', Mockery::on(fn (array $c): bool => $c['archived']['no_site'] === 1))->once();
        $this->assertTrue(Cache::lock('outreach:contacts-tidy', 1)->get(), 'the lock is released');
    }

    public function test_the_batch_setting_caps_the_run(): void
    {
        config(['outreach.tidy.enabled' => true, 'outreach.tidy.batch' => 1]);
        $leads = [$this->oldLead(), $this->oldLead()];

        $this->artisan('outreach:contacts-tidy')->assertSuccessful();

        $this->assertSame(1, collect($leads)->filter(fn (Company $l): bool => $l->fresh()->stage === Stage::CLOSED_NO_CONTACT)->count());
    }

    public function test_a_run_in_progress_blocks_another(): void
    {
        config(['outreach.tidy.enabled' => true]);
        $lead = $this->oldLead();
        $this->assertTrue(Cache::lock('outreach:contacts-tidy', 60)->get());

        $this->artisan('outreach:contacts-tidy')->expectsOutputToContain('Another contacts tidy run is in progress.')->assertSuccessful();

        $this->assertSame(Stage::FOUND, $lead->fresh()->stage);
    }

    /** Archives $lead through a tidy run at $when (Asia/Tashkent); its site answers 404, so the reason is no_site. */
    private function archivedByTidyAt(string $when): Company
    {
        $this->travelTo(Carbon::parse($when, 'Asia/Tashkent'));
        $lead = $this->oldLead();
        app(ContactsTidy::class)->run(300, now()->addHour());
        $this->assertSame(Stage::CLOSED_NO_CONTACT, $lead->fresh()->stage);

        return $lead;
    }

    public function test_reopen_since_moves_back_every_lead_the_tidy_archived_since_then(): void
    {
        $before = $this->archivedByTidyAt('2031-04-01 01:00');
        $first = $this->archivedByTidyAt('2031-04-02 01:00');
        $second = $this->archivedByTidyAt('2031-04-02 01:30');
        $this->travelTo(Carbon::parse('2031-04-02 09:00', 'Asia/Tashkent'));
        $byPerson = $this->company($owner = $this->viloyat(), ['stage' => Stage::FOUND]);
        app(StageMachine::class)->move(Actor::ui($owner), $byPerson->id, Stage::CLOSED_NO_CONTACT);

        $this->artisan('outreach:contacts-tidy', ['--reopen-since' => '2031-04-02 00:00'])
            ->expectsOutputToContain('Reopened 2 leads the tidy archived since 2031-04-02 00:00 (Asia/Tashkent).')
            ->assertSuccessful();

        foreach ([$first, $second] as $lead) {
            $this->assertSame(Stage::FOUND, $lead->fresh()->stage);
            $audit = AuditEntry::query()->where('entity_id', $lead->id)->where('action', 'company.stage_changed')->orderByDesc('created_at')->first();
            $this->assertEquals(['from' => Stage::CLOSED_NO_CONTACT, 'to' => Stage::FOUND, 'reason' => 'tidy_reopened'], $audit->payload_json);
            $this->assertSame('system', $audit->actor);
        }
        $this->assertSame(Stage::CLOSED_NO_CONTACT, $before->fresh()->stage, 'archived before the given time');
        $this->assertSame(Stage::CLOSED_NO_CONTACT, $byPerson->fresh()->stage, 'archived by a person, not by the tidy');

    }

    public function test_leads_reopened_in_bulk_wait_three_days_and_are_read_again(): void
    {
        $lead = $this->archivedByTidyAt('2031-04-02 01:00');
        $this->travelTo(Carbon::parse('2031-04-02 09:00', 'Asia/Tashkent'));
        $this->artisan('outreach:contacts-tidy', ['--reopen-since' => '2031-04-02 00:00'])->assertSuccessful();

        $this->travelTo(Carbon::parse('2031-04-05 01:00', 'Asia/Tashkent')); // 2 days 16 hours after the reopen
        app(ContactsTidy::class)->run(300, now()->addHour());
        $this->assertSame(Stage::FOUND, $lead->fresh()->stage);

        $this->travelTo(Carbon::parse('2031-04-06 01:00', 'Asia/Tashkent')); // 3 days 16 hours after it
        app(ContactsTidy::class)->run(300, now()->addHour());
        $this->assertSame(Stage::CLOSED_NO_CONTACT, $lead->fresh()->stage, 'read again: the site still answers 404');
    }

    public function test_reopen_since_with_dry_run_only_lists_the_leads(): void
    {
        $lead = $this->archivedByTidyAt('2031-04-02 01:00');

        $this->artisan('outreach:contacts-tidy', ['--reopen-since' => '2031-04-02 00:00', '--dry-run' => true])
            ->expectsOutputToContain('Would reopen 1 lead the tidy archived since 2031-04-02 00:00 (Asia/Tashkent):')
            ->expectsOutputToContain($lead->name.' ('.$lead->domain.'): no_site')
            ->assertSuccessful();

        $this->assertSame(Stage::CLOSED_NO_CONTACT, $lead->fresh()->stage);
    }

    public function test_reopen_since_skips_a_lead_that_already_left_the_archive(): void
    {
        $lead = $this->archivedByTidyAt('2031-04-02 01:00');
        app(StageMachine::class)->move(Actor::system(), $lead->id, Stage::BLOCKED_SANCTIONS);

        $this->artisan('outreach:contacts-tidy', ['--reopen-since' => '2031-04-02 00:00'])
            ->expectsOutputToContain('Reopened 0 leads')
            ->assertSuccessful();

        $this->assertSame(Stage::BLOCKED_SANCTIONS, $lead->fresh()->stage);
    }

    public function test_dry_run_without_reopen_since_is_refused_and_runs_nothing(): void
    {
        config(['outreach.tidy.enabled' => true]);
        $lead = $this->oldLead();

        $this->artisan('outreach:contacts-tidy', ['--dry-run' => true])
            ->expectsOutputToContain('--dry-run only works with --reopen-since')
            ->assertExitCode(1);

        $this->assertSame(Stage::FOUND, $lead->fresh()->stage);
        Http::assertNothingSent();
    }

    public function test_reopen_since_refuses_a_malformed_time(): void
    {
        $this->artisan('outreach:contacts-tidy', ['--reopen-since' => '02.04.2031'])
            ->expectsOutputToContain('--reopen-since must be "YYYY-MM-DD HH:MM"')
            ->assertFailed();
    }

    public function test_the_settings_have_their_defaults(): void
    {
        $config = require base_path('config/outreach.php');

        $this->assertSame(['enabled' => true, 'batch' => 300, 'minutes' => 240, 'verify_own_domain' => true], $config['tidy']);
    }

    public function test_now_takes_young_leads_and_batch_overrides_the_setting_for_one_run(): void
    {
        config(['outreach.tidy.enabled' => true, 'outreach.tidy.batch' => 1]);
        $young = [];
        foreach (range(1, 3) as $i) {
            $company = $this->company($this->viloyat(), ['domain' => 'cmd-young-'.Str::lower(Str::random(8)).'.test']);
            $company->forceFill(['created_at' => now()->subHours(2), 'stage_changed_at' => now()->subHours(2)])->save();
            $young[] = $company;
        }

        $this->artisan('outreach:contacts-tidy')->assertSuccessful();
        Http::assertNothingSent();

        $this->artisan('outreach:contacts-tidy', ['--now' => true, '--batch' => 2])->assertSuccessful();
        // A young lead whose home page is missing is left in found (unsure), but its site was read.
        $read = collect($young)->filter(fn (Company $c): bool => Http::recorded(fn ($r): bool => str_contains($r->url(), $c->domain))->isNotEmpty());
        $this->assertCount(2, $read, '--batch=2 for this run, not the setting 1');
        collect($young)->each(fn (Company $c) => $this->assertSame(Stage::FOUND, $c->fresh()->stage));
    }

    public function test_batch_must_be_a_positive_number(): void
    {
        $this->artisan('outreach:contacts-tidy', ['--batch' => '0'])->expectsOutputToContain('--batch')->assertFailed();
        $this->artisan('outreach:contacts-tidy', ['--batch' => 'many'])->assertFailed();
    }
}
