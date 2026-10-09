<?php

declare(strict_types=1);

namespace Tests\Feature\Advisor\Outreach;

use App\Domains\Advisor\Outreach\Models\Message;
use App\Domains\Advisor\Outreach\Models\Reply;
use App\Domains\Advisor\Outreach\Support\Stage;
use Illuminate\Support\Carbon;

/**
 * Daily dynamics for the statistics charts: per Tashkent day, what was found,
 * drafted, approved, sent, bounced and answered — scoped like the rest of the CRM.
 */
class StatsTimelineTest extends OutreachTestCase
{
    private const BASE = '/api/advisor/outreach/stats/daily';

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_a_day_of_activity_is_counted_on_its_tashkent_date(): void
    {
        // 20:30 UTC on the 7th is 01:30 on the 8th in Tashkent.
        $this->travelTo(Carbon::parse('2026-10-07 20:30:00', 'UTC'));
        $owner = $this->tuman();
        $company = $this->company($owner, ['tier' => 'A', 'stage' => Stage::SENT]);
        $contact = $this->contact($company);
        $sent = $this->draft($contact);
        $sent->forceFill(['status' => Message::SENT, 'approved_at' => now(), 'sent_at' => now()])->save();
        $bounced = $this->draft($contact, ['sequence_step' => 2]);
        $bounced->forceFill(['status' => Message::BOUNCED, 'sent_at' => now()])->save();
        Reply::query()->create([
            'message_id' => $sent->id, 'company_id' => $company->id, 'contact_id' => $contact->id, 'kind' => 'reply',
            'from_email' => $contact->email, 'received_at' => now(), 'body_text' => 'Interested', 'classification' => 'interested',
        ]);

        $data = $this->actingAs($owner, 'sanctum')->getJson(self::BASE.'?days=7')->assertOk()->json();

        $this->assertCount(7, $data['days']);
        $today = end($data['days']);
        $this->assertSame('2026-10-08', $today['date'], 'the last day is today in Tashkent');
        $this->assertSame(
            ['leads' => 1, 'contacts' => 1, 'drafted' => 2, 'approved' => 1, 'sent' => 2, 'bounced' => 1, 'replies' => 1, 'positive' => 1],
            array_intersect_key($today, array_flip(['leads', 'contacts', 'drafted', 'approved', 'sent', 'bounced', 'replies', 'positive'])),
        );
        $this->assertSame(0, $data['days'][0]['sent'], 'earlier days are filled with zeros');
        $this->assertSame(1, $data['by_stage'][Stage::SENT]);
        $this->assertSame(2, collect($data['hourly_today'])->firstWhere('hour', 1)['sent'], '01:xx Tashkent');
        $this->assertNull($data['pace'], 'sending pace is for approvers only');
    }

    public function test_a_letter_the_mail_server_never_delivered_is_not_counted_as_sent(): void
    {
        // outreach:reconcile-undelivered cancels it and keeps its sent_at as history.
        $this->travelTo(Carbon::parse('2026-10-07 08:30:00', 'UTC'));
        $owner = $this->tuman();
        $contact = $this->contact($this->company($owner, ['tier' => 'A', 'stage' => Stage::SENT]));
        $this->draft($contact)->forceFill(['status' => Message::SENT, 'sent_at' => now()])->save();
        $this->draft($contact, ['sequence_step' => 2, 'status' => Message::CANCELLED])
            ->forceFill(['last_error' => 'undelivered:mail_server_offline', 'sent_at' => now()])->save();

        $data = $this->actingAs($owner, 'sanctum')->getJson(self::BASE.'?days=1')->assertOk()->json();

        $this->assertSame(1, end($data['days'])['sent']);
        $this->assertSame(1, collect($data['hourly_today'])->firstWhere('hour', 13)['sent'], '13:xx Tashkent');
    }

    public function test_approvers_see_the_sending_pace(): void
    {
        $this->actingAs($this->viloyat(), 'sanctum')->getJson(self::BASE)->assertOk()
            ->assertJsonStructure(['days', 'by_stage', 'hourly_today', 'pace' => ['daily_cap', 'hourly_cap', 'sent_today']])
            ->assertJsonCount(30, 'days');
    }
}
