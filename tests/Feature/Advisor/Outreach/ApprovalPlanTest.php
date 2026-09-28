<?php

declare(strict_types=1);

namespace Tests\Feature\Advisor\Outreach;

use App\Domains\Advisor\Outreach\Models\Contact;
use App\Domains\Advisor\Outreach\Models\Message;
use App\Domains\Advisor\Outreach\Models\Sender;
use App\Domains\Advisor\Outreach\Support\Stage;
use App\Models\User;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;

/**
 * The approval queue shows only what should be approved today, in priority
 * order, and the plan says how many (docs/outreach/API-approvals-plan-board.md).
 */
class ApprovalPlanTest extends OutreachTestCase
{
    private const BASE = '/api/advisor/outreach';

    private User $owner;

    private User $approver;

    protected function setUp(): void
    {
        parent::setUp();
        $this->owner = $this->tuman();
        $this->approver = $this->viloyat();

        // The queue and capacity are global: park the dev DB's mailboxes and letters (rolled back after the test).
        Sender::query()->update(['active' => false]);
        Message::query()->whereIn('status', [Message::DRAFT, Message::APPROVED, Message::SENDING])->update(['status' => Message::CANCELLED]);
    }

    /** @param  array<string, mixed>  $attrs */
    private function lead(array $attrs = []): Contact
    {
        return $this->contact($this->company($this->owner, $attrs + ['tier' => 'A', 'icp_score' => 80, 'stage' => Stage::AWAITING_APPROVAL]));
    }

    /**
     * A 3-letter series; $steps overrides per step (1..3).
     *
     * @param  array<int, array<string, mixed>>  $steps
     * @return array<int, Message>
     */
    private function series(Contact $contact, array $steps = []): array
    {
        $seriesId = (string) Str::uuid();
        $out = [];
        foreach ([1, 2, 3] as $step) {
            $out[$step] = $this->draft($contact, ($steps[$step] ?? []) + ['series_id' => $seriesId, 'sequence_step' => $step]);
        }

        return $out;
    }

    private function queue(string $view, array $query = []): TestResponse
    {
        return $this->actingAs($this->approver, 'sanctum')
            ->getJson(self::BASE.'/approvals?'.http_build_query(['view' => $view, 'owner' => $this->owner->id] + $query))
            ->assertOk();
    }

    public function test_letter_one_is_due_today_and_follow_ups_wait_for_it(): void
    {
        $letters = $this->series($this->lead());

        $today = $this->queue('today')->json('data');
        $this->assertSame([$letters[1]->id], array_column($today, 'id'));
        $this->assertSame(['today', 'first_letter', 1], [$today[0]['bucket'], $today[0]['kind'], $today[0]['rank']]);

        $upcoming = $this->queue('upcoming')->json('data');
        $this->assertSame([$letters[2]->id, $letters[3]->id], array_column($upcoming, 'id'));
        $this->assertNull($upcoming[0]['due_at'], 'undated until letter 1 is sent');
        $this->assertNull($upcoming[0]['rank']);
    }

    public function test_due_follow_ups_come_first_then_first_letters_by_tier_and_score(): void
    {
        $sent = $this->lead(['stage' => Stage::SENT]);
        $follow = $this->series($sent, [
            1 => ['status' => Message::SENT, 'sent_at' => now()->subDays(5)],
            2 => ['scheduled_for' => now()->subDay()],
            3 => ['scheduled_for' => now()->addDays(5)],
        ]);
        $b = $this->draft($this->lead(['tier' => 'B', 'icp_score' => 55]));
        $a = $this->draft($this->lead(['tier' => 'A', 'icp_score' => 90]));
        $a2 = $this->draft($this->lead(['tier' => 'A', 'icp_score' => 72]));

        $today = $this->queue('today')->json('data');
        $this->assertSame([$follow[2]->id, $a->id, $a2->id, $b->id], array_column($today, 'id'));
        $this->assertSame(['follow_up', 1], [$today[0]['kind'], $today[0]['overdue_days']]);
        $this->assertSame([1, 2, 3, 4], array_column($today, 'rank'));

        $this->assertSame([$follow[3]->id], array_column($this->queue('upcoming')->json('data'), 'id'), 'letter 3 is not due yet');

        // Ranks continue across pages.
        $page2 = $this->queue('today', ['per_page' => 2, 'page' => 2])->json('data');
        $this->assertSame([$a2->id, $b->id], array_column($page2, 'id'));
        $this->assertSame([3, 4], array_column($page2, 'rank'));
    }

    public function test_letters_that_cannot_be_approved_are_blocked_with_the_reason(): void
    {
        $lowTier = $this->draft($this->lead(['tier' => 'C', 'icp_score' => 30]));
        $optedOut = $this->draft($this->contact($this->company($this->owner, ['tier' => 'A', 'icp_score' => 80, 'stage' => Stage::AWAITING_APPROVAL]), ['do_not_contact' => true]));
        $replied = $this->series($this->lead(['stage' => Stage::REPLIED]), [
            1 => ['status' => Message::SENT, 'sent_at' => now()->subDays(5)],
            2 => ['scheduled_for' => now()->subDay()],
            3 => ['scheduled_for' => now()->addDays(5)],
        ]);

        $this->assertSame([], $this->queue('today')->json('data'));
        $this->assertSame([], $this->queue('upcoming')->json('data'));

        $checks = collect($this->queue('blocked')->json('data'))->pluck('check', 'id')->all();
        $this->assertEquals([
            $lowTier->id => 'low_tier',
            $optedOut->id => 'contact_inactive',
            $replied[2]->id => 'series_stopped',
            $replied[3]->id => 'series_stopped',
        ], $checks);
    }

    public function test_plan_suggests_the_free_sending_capacity(): void
    {
        $sender = Sender::query()->create([
            'email' => 'plan'.Str::random(5).'@invest.test', 'mailer' => 'outreach', 'display_name' => 'Plan',
            'warmup_started_on' => now()->subDays(60)->toDateString(), 'daily_cap_max' => 40, 'active' => true,
        ]);
        $this->draft($this->lead(), ['status' => Message::APPROVED]);                                   // queued today
        $this->draft($this->lead(), ['status' => Message::SENT, 'sent_at' => now()])                    // sent today
            ->forceFill(['sender_id' => $sender->id, 'claimed_at' => now()])->save();
        $this->series($this->lead());                                                                   // 1 due, 2 upcoming (undated)
        $this->draft($this->lead());                                                                    // 1 due
        $this->draft($this->lead(['tier' => 'C', 'icp_score' => 10]));                                  // blocked

        $plan = $this->actingAs($this->approver, 'sanctum')->getJson(self::BASE.'/approvals/plan')->assertOk()->json();

        $this->assertSame(['total' => 40, 'sent_today' => 1, 'queued_today' => 1, 'free' => 38], $plan['capacity']);
        $this->assertSame(['total' => 2, 'follow_ups' => 0, 'first_letters' => 2], $plan['due']);
        $this->assertSame(2, $plan['upcoming']['total']);
        $this->assertSame(['total' => 1, 'by_check' => ['low_tier' => 1]], $plan['blocked']);
        $this->assertSame([2, 'capacity'], [$plan['suggested'], $plan['suggested_basis']]);
    }

    public function test_plan_without_mailboxes_uses_the_default_daily_target(): void
    {
        config(['outreach.send.default_daily_approvals' => 2]);
        foreach (range(1, 3) as $_) {
            $this->draft($this->lead());
        }

        $plan = $this->actingAs($this->approver, 'sanctum')->getJson(self::BASE.'/approvals/plan')->assertOk()->json();

        $this->assertSame(0, $plan['capacity']['total']);
        $this->assertSame([2, 'default'], [$plan['suggested'], $plan['suggested_basis']]);
    }

    public function test_only_approvers_see_the_plan(): void
    {
        $this->actingAs($this->owner, 'sanctum')->getJson(self::BASE.'/approvals/plan')->assertForbidden();
    }
}
