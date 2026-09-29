<?php

declare(strict_types=1);

namespace Tests\Feature\Advisor\Outreach\Pipeline;

use App\Domains\Advisor\Outreach\Models\AuditEntry;
use App\Domains\Advisor\Outreach\Services\SeriesService;
use App\Domains\Advisor\Outreach\Services\StageMachine;
use App\Domains\Advisor\Outreach\Support\Actor;
use App\Domains\Advisor\Outreach\Support\Stage;
use Tests\Feature\Advisor\Outreach\OutreachTestCase;

/** Spec 2026-09-29 §2.3, §3: the pipeline acts as the system and marks its drafts. */
class PipelineSchemaTest extends OutreachTestCase
{
    private function steps(): array
    {
        return [['subject' => 'A centre for Acme', 'body' => 'Dear Jane Doe, a body long enough for the rules.']];
    }

    public function test_system_verifies_a_lead_and_drafts_a_series_marked_local_ai(): void
    {
        $company = $this->company($this->viloyat(), ['tier' => 'A', 'sanctions_status' => 'clear']);
        $contact = $this->contact($company);

        app(StageMachine::class)->move(Actor::system(), $company->id, Stage::VERIFIED, 'pipeline_verified');
        $result = app(SeriesService::class)->create(Actor::system(), [
            'contact_id' => $contact->id, 'language' => 'en', 'steps' => $this->steps(),
        ]);

        $this->assertSame(Stage::AWAITING_APPROVAL, $result['company']->stage);
        $this->assertSame('local_ai', $result['messages']->first()->fresh()->drafted_by);
        $this->assertTrue(AuditEntry::query()->where('action', 'company.stage_changed')
            ->where('actor', 'system')->where('entity_id', $company->id)->exists());
    }

    public function test_drafted_by_follows_the_channel_and_is_presented(): void
    {
        $viloyat = $this->viloyat();
        $company = $this->company($viloyat, ['tier' => 'A', 'stage' => Stage::VERIFIED]);
        $contact = $this->contact($company);

        $series = app(SeriesService::class)->create(Actor::ui($viloyat), [
            'contact_id' => $contact->id, 'language' => 'en', 'steps' => $this->steps(),
        ]);
        $this->assertSame('person', $series['messages']->first()->fresh()->drafted_by);

        $this->actingAs($viloyat, 'sanctum')->getJson('/api/advisor/outreach/companies/'.$company->id)
            ->assertOk()
            ->assertJsonPath('messages.0.drafted_by', 'person')
            ->assertJsonPath('company.facts', null)
            ->assertJsonPath('company.pipeline_parked_at', null);
    }

    public function test_an_unknown_provenance_is_refused(): void
    {
        $company = $this->company($this->viloyat(), ['tier' => 'A', 'stage' => Stage::VERIFIED]);
        $contact = $this->contact($company);

        $this->expectException(\InvalidArgumentException::class);
        app(SeriesService::class)->create(Actor::system(), [
            'contact_id' => $contact->id, 'language' => 'en', 'steps' => $this->steps(),
        ], 'robot');
    }

    public function test_facts_are_stored_as_an_array(): void
    {
        $company = $this->company($this->viloyat());
        $company->forceFill(['facts' => ['status' => 'ok', 'what_they_do' => 'Acme builds apps.', 'facts' => []]])->save();

        $this->assertSame('ok', $company->fresh()->facts['status']);
        $this->assertSame(0, $company->fresh()->pipeline_attempts);
    }
}
