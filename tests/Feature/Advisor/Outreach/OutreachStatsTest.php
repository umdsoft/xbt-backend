<?php

declare(strict_types=1);

namespace Tests\Feature\Advisor\Outreach;

use App\Domains\Advisor\Outreach\Models\Company;
use App\Domains\Advisor\Outreach\Models\Message;
use App\Domains\Advisor\Outreach\Models\Reply;

/**
 * Funnel statistics count real outcomes: human replies (not bounces or
 * auto-replies), interested replies as positive, and a per-industry split.
 */
class OutreachStatsTest extends OutreachTestCase
{
    private const BASE = '/api/advisor/outreach';

    private function inbound(Company $company, string $kind, ?string $classification): void
    {
        $contact = $this->contact($company);
        $message = $this->draft($contact, ['status' => Message::SENT]);
        Reply::query()->create([
            'message_id' => $message->id, 'company_id' => $company->id, 'contact_id' => $contact->id,
            'kind' => $kind, 'from_email' => $contact->email, 'received_at' => now(),
            'subject' => 'Re: Khorezm', 'body_text' => '...', 'classification' => $classification,
        ]);
    }

    public function test_positive_counts_interested_replies_and_bounces_are_not_replies(): void
    {
        $owner = $this->tuman();
        $at = ['country_code' => ($country = $this->isolatedCountry())->code];
        $this->inbound($this->company($owner, $at + ['industry' => 'outsourcing']), 'reply', 'interested');
        $this->inbound($this->company($owner, $at + ['industry' => 'outsourcing']), 'bounce', 'bounce');
        $this->inbound($this->company($owner, $at + ['industry' => 'bpo_kpo']), 'auto_reply', 'auto_reply');

        $this->actingAs($owner, 'sanctum')->getJson(self::BASE.'/stats?wave='.$country->wave)->assertOk()
            ->assertJsonPath('totals.sent', 3)
            ->assertJsonPath('totals.replied', 1)
            ->assertJsonPath('totals.positive', 1);
    }

    public function test_stats_are_split_by_industry(): void
    {
        $owner = $this->tuman();
        $at = ['country_code' => ($country = $this->isolatedCountry())->code];
        $this->company($owner, $at + ['industry' => 'outsourcing']);
        $this->company($owner, $at + ['industry' => 'outsourcing']);
        $this->company($owner, $at + ['industry' => 'gamedev']);
        $this->company($owner, $at);

        $found = collect($this->actingAs($owner, 'sanctum')->getJson(self::BASE.'/stats?wave='.$country->wave)->assertOk()->json('by_industry'))
            ->pluck('found', 'industry')->all();

        $this->assertEquals(['outsourcing' => 2, 'gamedev' => 1, 'unknown' => 1], $found);
    }
}
