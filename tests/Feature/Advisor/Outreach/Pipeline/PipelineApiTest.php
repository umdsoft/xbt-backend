<?php
// tests/Feature/Advisor/Outreach/Pipeline/PipelineApiTest.php

declare(strict_types=1);

namespace Tests\Feature\Advisor\Outreach\Pipeline;

use App\Domains\Advisor\Outreach\Models\AuditEntry;
use App\Domains\Advisor\Outreach\Services\Letters\LetterTemplates;
use Tests\Feature\Advisor\Outreach\OutreachTestCase;

class PipelineApiTest extends OutreachTestCase
{
    private const BASE = '/api/advisor/outreach/sending/pipeline';

    public function test_only_approvers_see_the_pipeline(): void
    {
        $this->actingAs($this->tuman(), 'sanctum')->getJson(self::BASE)->assertForbidden();
    }

    public function test_status_shape_and_retry(): void
    {
        config(['outreach.pipeline.approved_templates' => ['en' => LetterTemplates::fingerprint('en')]]);
        $parked = $this->company($this->viloyat());
        $parked->forceFill(['pipeline_parked_at' => now(), 'pipeline_error' => 'series: suppressed', 'pipeline_attempts' => 3])->save();
        $api = $this->actingAs($this->viloyat(), 'sanctum');

        $api->getJson(self::BASE)->assertOk()
            ->assertJsonStructure(['enabled', 'node', 'queue' => ['to_verify', 'to_facts', 'waiting_sanctions', 'to_draft'],
                'drafted_today', 'drafted_total', 'draft_limit', 'templates' => ['available', 'approved'], 'parked'])
            ->assertJsonPath('templates.approved', ['en'])
            ->assertJsonFragment(['company_id' => $parked->id, 'error' => 'series: suppressed']);

        $api->postJson(self::BASE.'/'.$parked->id.'/retry')->assertOk()->assertJsonPath('company.company_id', $parked->id);
        $fresh = $parked->fresh();
        $this->assertNull($fresh->pipeline_parked_at);
        $this->assertSame(0, $fresh->pipeline_attempts);
        $this->assertNull($fresh->pipeline_error);
        $this->assertTrue(AuditEntry::query()->where('action', 'pipeline.retry')->where('entity_id', $parked->id)->exists());

        $api->postJson(self::BASE.'/not-a-uuid/retry')->assertNotFound();
    }
}
