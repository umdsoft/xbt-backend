<?php
// tests/Feature/Advisor/Outreach/Pipeline/PipelineApiTest.php

declare(strict_types=1);

namespace Tests\Feature\Advisor\Outreach\Pipeline;

use App\Domains\Advisor\Outreach\Models\AuditEntry;
use App\Domains\Advisor\Outreach\Models\Message;
use App\Domains\Advisor\Outreach\Services\Letters\LetterTemplates;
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
        $parked->forceFill(['pipeline_parked_at' => now(), 'pipeline_error' => 'series: suppressed', 'pipeline_attempts' => 3, 'pipeline_tried_at' => now()])->save();
        $api = $this->actingAs($this->viloyat(), 'sanctum');

        $api->getJson(self::BASE)->assertOk()
            ->assertJsonStructure(['enabled', 'node', 'queue' => ['to_verify', 'to_facts', 'waiting_sanctions', 'waiting_template', 'to_draft'],
                'drafted_today', 'drafted_total', 'draft_limit', 'templates' => ['available', 'approved', 'waiting'], 'parked'])
            ->assertJsonPath('templates.approved', ['en'])
            ->assertJsonFragment(['company_id' => $parked->id, 'error' => 'series: suppressed']);

        $api->postJson(self::BASE.'/'.$parked->id.'/retry')->assertOk()->assertJsonPath('company.company_id', $parked->id);
        $fresh = $parked->fresh();
        $this->assertNull($fresh->pipeline_parked_at);
        $this->assertSame(0, $fresh->pipeline_attempts);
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
