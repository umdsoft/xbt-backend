<?php

declare(strict_types=1);

namespace Tests\Feature\Advisor\Outreach;

use App\Domains\Advisor\Outreach\Models\Message;
use App\Domains\Advisor\Outreach\Models\Reply;
use App\Domains\Advisor\Outreach\Support\Stage;
use Illuminate\Support\Carbon;

/**
 * Owner decision 2026-09-29: district advisors (tuman) watch the whole foreign
 * investor pipeline — every lead on the list and board, and the statistics —
 * but read-only. Letters, replies and the history of someone else's lead stay
 * hidden, and nothing on it can be changed.
 */
class OutreachObserverTest extends OutreachTestCase
{
    private const BASE = '/api/advisor/outreach';

    public function test_board_counts_every_lead_and_only_own_cards_are_editable(): void
    {
        $observer = $this->tuman();
        $at = ['country_code' => ($country = $this->isolatedCountry())->code];
        $this->company($observer, $at);
        $this->company($this->viloyat(), $at);
        $this->company($this->viloyat(), $at + ['stage' => Stage::VERIFIED]);

        $columns = collect($this->actingAs($observer, 'sanctum')->getJson(self::BASE.'/companies/board?country='.$country->code)
            ->assertOk()->json('columns'))->keyBy('stage');

        $this->assertSame(2, $columns['found']['count']);
        $this->assertSame(1, $columns['verified']['count']);
        $this->assertEqualsCanonicalizing([true, false], array_column($columns['found']['items'], 'can_edit'));
        $this->assertSame([false], array_column($columns['verified']['items'], 'can_edit'));
    }

    public function test_statistics_cover_every_lead_without_the_owner_breakdown(): void
    {
        // A day of its own: the daily chart has no filter and the dev database has other leads.
        $this->travelTo(Carbon::parse('2031-03-17 09:00', 'Asia/Tashkent'));
        $observer = $this->tuman();
        $at = ['country_code' => ($country = $this->isolatedCountry())->code];
        $this->company($observer, $at + ['industry' => 'outsourcing']);
        $this->company($this->viloyat(), $at + ['industry' => 'outsourcing']);
        $this->company($this->viloyat(), $at + ['industry' => 'gamedev']);

        $stats = $this->actingAs($observer, 'sanctum')->getJson(self::BASE.'/stats?wave='.$country->wave)->assertOk();
        $this->assertEquals(['outsourcing' => 2, 'gamedev' => 1], collect($stats->json('by_industry'))->pluck('found', 'industry')->all());
        $this->assertArrayNotHasKey('by_owner', $stats->json());

        $daily = $this->actingAs($observer, 'sanctum')->getJson(self::BASE.'/stats/daily?days=1')->assertOk();
        $this->assertSame(3, $daily->json('days.0.leads'));
        $this->assertNull($daily->json('pace'), 'the sending pace stays with approvers');
    }

    public function test_foreign_lead_cannot_be_changed_and_its_thread_is_read_only(): void
    {
        $observer = $this->tuman();
        $company = $this->company($this->viloyat());
        $contact = $this->contact($company);
        $letter = $this->draft($contact, ['status' => Message::SENT, 'sent_at' => now()]);
        Reply::query()->create([
            'message_id' => $letter->id, 'company_id' => $company->id, 'contact_id' => $contact->id, 'kind' => 'reply',
            'from_email' => $contact->email, 'received_at' => now(), 'body_text' => 'Interested', 'classification' => 'interested',
        ]);
        $api = $this->actingAs($observer, 'sanctum');

        $api->postJson(self::BASE.'/companies/'.$company->id.'/stage', ['to' => Stage::VERIFIED])->assertNotFound();
        $api->postJson(self::BASE.'/contacts', ['company_id' => $company->id, 'full_name' => 'X', 'email' => 'x@'.$company->domain])->assertNotFound();
        // Owner decision 2026-10-13 (outreach.observe_threads): the thread and replies are readable, never actionable.
        $api->getJson(self::BASE.'/companies/'.$company->id.'/thread')->assertOk();
        $api->get(self::BASE.'/messages/'.$letter->id.'/preview')->assertNotFound();
        $this->assertSame(0, $api->getJson(self::BASE.'/replies?needs_attention=1')->assertOk()->json('meta.total'));

        $this->assertSame(Stage::FOUND, $company->fresh()->stage);
    }
}
