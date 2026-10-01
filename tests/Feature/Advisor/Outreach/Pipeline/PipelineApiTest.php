<?php

// tests/Feature/Advisor/Outreach/Pipeline/PipelineApiTest.php

declare(strict_types=1);

namespace Tests\Feature\Advisor\Outreach\Pipeline;

use App\Domains\Advisor\Outreach\Models\AuditEntry;
use App\Domains\Advisor\Outreach\Models\Company;
use App\Domains\Advisor\Outreach\Models\Message;
use App\Domains\Advisor\Outreach\Services\Letters\LetterTemplates;
use App\Domains\Advisor\Outreach\Services\Pipeline\PipelineHealth;
use App\Domains\Advisor\Outreach\Services\Pipeline\PipelineSchedule;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Advisor\Outreach\OutreachTestCase;

class PipelineApiTest extends OutreachTestCase
{
    private const BASE = '/api/advisor/outreach/sending/pipeline';

    protected function tearDown(): void
    {
        $this->travelBack();
        parent::tearDown();
    }

    public function test_only_approvers_see_the_pipeline(): void
    {
        $this->actingAs($this->tuman(), 'sanctum')->getJson(self::BASE)->assertForbidden();
    }

    public function test_status_shape_and_retry(): void
    {
        config(['outreach.pipeline.approved_templates' => ['en' => LetterTemplates::fingerprint('en')]]);
        $parked = $this->company($this->viloyat());
        $parked->forceFill(['pipeline_parked_at' => now(), 'pipeline_error' => 'series: suppressed', 'pipeline_attempts' => 3, 'pipeline_errors' => 3, 'pipeline_tried_at' => now()])->save();
        $api = $this->actingAs($this->viloyat(), 'sanctum');

        $api->getJson(self::BASE)->assertOk()
            ->assertJsonStructure(['enabled', 'node', 'queue' => ['to_verify', 'to_facts', 'waiting_sanctions', 'waiting_template', 'to_draft'],
                'facts_today' => ['ok', 'thin', 'no_site'], 'drafted_today', 'drafted_total', 'draft_limit', 'templates' => ['available', 'approved', 'waiting'], 'parked', 'parked_total', 'canary_invalid',
                'sanctions' => ['enabled', 'dataset_updated_at', 'stale', 'refresh_error', 'possible', 'possible_total'], 'sanctions_today' => ['clear', 'possible']])
            ->assertJsonPath('templates.approved', ['en'])
            // The list stops at 50; the total says how many there are (the panel shows "N дан 50 таси").
            ->assertJsonPath('parked_total', Company::query()->whereNotNull('pipeline_parked_at')->count())
            ->assertJsonFragment(['company_id' => $parked->id, 'error' => 'series: suppressed']);

        $api->postJson(self::BASE.'/'.$parked->id.'/retry')->assertOk()->assertJsonPath('company.company_id', $parked->id);
        $fresh = $parked->fresh();
        $this->assertNull($fresh->pipeline_parked_at);
        $this->assertSame(0, $fresh->pipeline_attempts);
        $this->assertSame(0, $fresh->pipeline_errors);
        $this->assertNull($fresh->pipeline_error);
        $this->assertNull($fresh->pipeline_tried_at); // back in ICP order
        $this->assertTrue(AuditEntry::query()->where('action', 'pipeline.retry')->where('entity_id', $parked->id)->exists());

        $api->postJson(self::BASE.'/not-a-uuid/retry')->assertNotFound();
    }

    /**
     * created_at is a naive `timestamp` column holding UTC (PipelineStatus::summary
     * doc comment). The Tashkent day (UTC+5, no DST) starts 5 hours before UTC
     * midnight, so 2026-09-30 19:00:00 UTC is the first instant of "today" in
     * Tashkent even though it is still 2026-09-30 in UTC.
     */
    public function test_drafted_today_follows_the_tashkent_day(): void
    {
        $this->travelTo(Carbon::create(2026, 10, 1, 4, 30, 0, 'UTC'));

        $api = $this->actingAs($this->viloyat(), 'sanctum');
        $baseline = $api->getJson(self::BASE)->assertOk()->json();

        $contact = $this->contact($this->company($this->viloyat()));

        $yesterdayInTashkent = $this->draft($contact);
        $boundary = $this->draft($contact);
        $todayStepOne = $this->draft($contact);
        $todayStepTwo = $this->draft($contact, ['sequence_step' => 2]);
        $todayByPerson = $this->draft($contact);

        $this->markDrafted($yesterdayInTashkent, 'local_ai', '2026-09-30 18:59:00');
        $this->markDrafted($boundary, 'local_ai', '2026-09-30 19:00:00');
        $this->markDrafted($todayStepOne, 'local_ai', '2026-10-01 04:00:00');
        $this->markDrafted($todayStepTwo, 'local_ai', '2026-10-01 04:00:00');
        $this->markDrafted($todayByPerson, 'person', '2026-10-01 04:00:00');

        $result = $api->getJson(self::BASE)->assertOk()->json();

        $this->assertSame($baseline['drafted_today'] + 2, $result['drafted_today']);
        $this->assertSame($baseline['drafted_total'] + 3, $result['drafted_total']);
    }

    public function test_retry_clears_facts_that_found_no_usable_site(): void
    {
        // no_site/thin may come from a transient failure or a wrong domain: "Қайта уриниш" reads the site again.
        $api = $this->actingAs($this->viloyat(), 'sanctum');
        $leads = [];
        foreach (['no_site', 'thin', 'ok'] as $status) {
            $leads[$status] = $this->company($this->viloyat());
            $leads[$status]->forceFill(['facts' => ['status' => $status, 'what_they_do' => '', 'facts' => []], 'pipeline_error' => 'x'])->save();
            $api->postJson(self::BASE.'/'.$leads[$status]->id.'/retry')->assertOk();
        }

        $this->assertNull($leads['no_site']->fresh()->facts);
        $this->assertNull($leads['thin']->fresh()->facts);
        $this->assertSame('ok', $leads['ok']->fresh()->facts['status']);
    }

    public function test_site_reads_of_the_tashkent_day_are_counted_by_outcome(): void
    {
        $this->travelTo(Carbon::create(2026, 10, 1, 4, 30, 0, 'UTC')); // 09:30 in Tashkent
        $api = $this->actingAs($this->viloyat(), 'sanctum');
        $baseline = $api->getJson(self::BASE)->assertOk()->json('facts_today');

        $reads = [
            ['ok', '2026-10-01T04:00:00+00:00'], ['no_site', '2026-09-30T19:00:00+00:00'], ['no_site', '2026-10-01T09:00:00+05:00'],
            ['thin', '2026-10-01T01:00:00+00:00'], ['no_site', '2026-09-30T18:59:00+00:00'], // the last one is yesterday in Tashkent
        ];
        foreach ($reads as [$status, $at]) {
            $this->company($this->viloyat())->forceFill(['facts' => ['status' => $status, 'fetched_at' => $at, 'facts' => []]])->save();
        }

        $today = $api->getJson(self::BASE)->assertOk()->json('facts_today');

        $this->assertSame(['ok' => $baseline['ok'] + 1, 'thin' => $baseline['thin'] + 1, 'no_site' => $baseline['no_site'] + 2], $today);
    }

    public function test_with_a_two_hour_cadence_a_finished_run_is_stuck_only_after_the_interval_and_45_minutes(): void
    {
        // Owner decision 2026-10-01: the pipeline runs every 2 hours.
        config(['outreach.pipeline.enabled' => true, 'outreach.pipeline.every_minutes' => 120]);
        $health = app(PipelineHealth::class);
        $api = $this->actingAs($this->viloyat(), 'sanctum');
        $now = Carbon::create(2026, 10, 1, 6, 0, 0, 'UTC');
        $this->travelTo($now);

        $health->runFinished('ok', $now->copy()->subMinutes(164));
        $api->getJson(self::BASE)->assertOk()->assertJsonPath('run.stuck', false);

        $health->runFinished('ok', $now->copy()->subMinutes(166));
        $api->getJson(self::BASE)->assertOk()->assertJsonPath('run.stuck', true);

        // a run that started and never finished is still flagged after 45 minutes, whatever the cadence
        $health->runStarted($now->copy()->subMinutes(46));
        $api->getJson(self::BASE)->assertOk()->assertJsonPath('run.stuck', true);
    }

    public function test_the_pipeline_is_scheduled_every_two_hours_by_default(): void
    {
        $this->assertSame(120, config('outreach.pipeline.every_minutes'));
        $this->assertSame('0 */2 * * *', PipelineSchedule::cron(120));
        $this->assertSame('*/5 * * * *', PipelineSchedule::cron(5));
        $this->assertSame('0 * * * *', PipelineSchedule::cron(60));
        $this->assertSame('*/5 * * * *', PipelineSchedule::cron(0)); // never more often than every 5 minutes

        $event = collect(app(Schedule::class)->events())
            ->first(fn ($e) => str_contains((string) $e->command, 'outreach:pipeline'));
        $this->assertNotNull($event);
        $this->assertSame('0 */2 * * *', $event->expression);
    }

    public function test_a_pipeline_that_stopped_running_is_flagged_while_enabled(): void
    {
        config(['outreach.pipeline.enabled' => true, 'outreach.pipeline.every_minutes' => 0]); // the 45-minute floor
        $health = app(PipelineHealth::class);
        $api = $this->actingAs($this->viloyat(), 'sanctum');
        $now = Carbon::create(2026, 10, 1, 6, 0, 0, 'UTC');
        $this->travelTo($now);

        $health->runStarted($now->copy()->subMinutes(44));
        $api->getJson(self::BASE)->assertOk()->assertJsonPath('run.stuck', false)->assertJsonPath('run.finished_at', null);

        // A run that started over 45 minutes ago and never finished died (killed, OOM, reboot).
        $health->runStarted($now->copy()->subMinutes(46));
        $health->runSkipped($now->copy()->subMinutes(2)); // the scheduler found the lock still held
        $api->getJson(self::BASE)->assertOk()->assertJsonPath('run.stuck', true)
            ->assertJsonPath('run.started_at', '2026-10-01T05:14:00+00:00')
            ->assertJsonPath('run.skipped_at', '2026-10-01T05:58:00+00:00');

        $health->runFinished('ok', $now->copy()->subMinutes(44));
        $api->getJson(self::BASE)->assertOk()->assertJsonPath('run.stuck', false)->assertJsonPath('run.outcome', 'ok');

        // Nothing has run for the interval (5 minutes at the floor) plus 45 minutes: the scheduler or the lock is stuck.
        $health->runStarted($now->copy()->subMinutes(50));
        $health->runFinished('ok', $now->copy()->subMinutes(49));
        $api->getJson(self::BASE)->assertOk()->assertJsonPath('run.stuck', false);
        $health->runStarted($now->copy()->subMinutes(52));
        $health->runFinished('ok', $now->copy()->subMinutes(51));
        $api->getJson(self::BASE)->assertOk()->assertJsonPath('run.stuck', true);

        config(['outreach.pipeline.enabled' => false]);
        $api->getJson(self::BASE)->assertOk()->assertJsonPath('run.stuck', false);
    }

    public function test_the_status_flags_an_invalid_canary_setting(): void
    {
        // Without a valid canary, dead domains cannot be told from an outage: the panel must say so.
        $api = $this->actingAs($this->viloyat(), 'sanctum');
        $settings = ['example.com' => false, ' Example.COM ' => false, 'https://example.com/' => true, 'example.com:8080' => true, '' => true, 'not a host' => true];

        foreach ($settings as $setting => $invalid) {
            config(['outreach.pipeline.canary_domain' => $setting]);
            $api->getJson(self::BASE)->assertOk()->assertJsonPath('canary_invalid', $invalid);
        }
    }

    public function test_only_approvers_can_retry(): void
    {
        $parked = $this->company($this->viloyat());
        $parked->forceFill(['pipeline_parked_at' => now(), 'pipeline_error' => 'series: suppressed', 'pipeline_attempts' => 3])->save();

        $this->actingAs($this->tuman(), 'sanctum')
            ->postJson(self::BASE.'/'.$parked->id.'/retry')
            ->assertForbidden();

        $fresh = $parked->fresh();
        $this->assertNotNull($fresh->pipeline_parked_at);
        $this->assertSame(3, $fresh->pipeline_attempts);
        $this->assertSame('series: suppressed', $fresh->pipeline_error);
    }

    /** drafted_by is not fillable (migration comment: local_ai|claude|person); set it directly. */
    private function markDrafted(Message $message, string $draftedBy, string $createdAtUtc): void
    {
        DB::connection('advisor')->table('outreach_messages')
            ->where('id', $message->id)
            ->update(['drafted_by' => $draftedBy, 'created_at' => $createdAtUtc]);
    }
}
