<?php

declare(strict_types=1);

namespace Tests\Feature\Advisor\Outreach;

use App\Domains\Advisor\Outreach\Models\Message;
use App\Domains\Advisor\Outreach\Models\Sender;
use App\Domains\Advisor\Outreach\Services\Sending\SendDispatcher;
use App\Domains\Advisor\Outreach\Support\Stage;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

/**
 * A mailbox's warm-up ramp counts from its first live letter, not from the
 * day it was added to the pool (PLAN-send.md §8).
 */
class SenderWarmupTest extends OutreachTestCase
{
    private const BASE = '/api/advisor/outreach/sending';

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        Sender::query()->update(['active' => false]);
        Message::query()->whereIn('status', [Message::APPROVED, Message::SENDING])->update(['status' => Message::DRAFT]);

        config([
            'mail.mailers.outreach' => ['transport' => 'array'],
            'outreach.send.identity' => ['name' => 'Test Sender', 'title' => 'Advisor', 'organization' => 'Khorezm Regional Government', 'address' => 'Urgench'],
            'outreach.send.warmup' => [10, 20, 30],
            'outreach.send.spacing_min' => 0,
            'outreach.send.spacing_max' => 0,
        ]);
        $this->country('XA')->forceFill(['timezone' => 'Europe/Berlin'])->save();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function addMailbox(string $email): Sender
    {
        $id = $this->actingAs($this->viloyat(), 'sanctum')->postJson(self::BASE.'/senders', [
            'email' => $email, 'display_name' => 'Investment team',
            'warmup_started_on' => '2026-09-01',   // ignored: the clock starts with the first live letter
            'daily_cap_max' => 40,
        ])->assertCreated()->json('sender.id');

        return Sender::query()->findOrFail($id);
    }

    private function approved(): Message
    {
        $c = $this->company($this->tuman(), ['tier' => 'A', 'sanctions_status' => 'clear', 'stage' => Stage::AWAITING_APPROVAL]);
        $m = $this->draft($this->contact($c), ['series_id' => (string) Str::uuid()]);
        $m->forceFill(['status' => Message::APPROVED, 'approved_by_user_id' => $this->viloyat()->id, 'approved_at' => now()])->save();

        return $m;
    }

    public function test_a_mailbox_added_weeks_before_go_live_starts_at_the_first_week_cap(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-09-01 08:00:00', 'UTC'));
        $sender = $this->addMailbox('invest'.Str::random(4).'@invest.test');
        $this->assertNull($sender->warmup_started_on);

        // Five weeks later, still nothing sent: first-week cap, not 40.
        $later = Carbon::parse('2026-10-07', 'Asia/Tashkent');
        $this->assertSame(10, $sender->fresh()->capOn($later));

        Carbon::setTestNow(Carbon::parse('2026-10-07 08:00:00', 'UTC'));
        $row = collect($this->actingAs($this->viloyat(), 'sanctum')->getJson(self::BASE)->assertOk()->json('senders'))
            ->firstWhere('id', $sender->id);
        $this->assertNull($row['warmup_started_on']);
        $this->assertSame(10, $row['cap_today']);
    }

    public function test_the_first_live_letter_starts_the_warmup_clock(): void
    {
        config(['outreach.send.mode' => 'live']);
        Carbon::setTestNow(Carbon::parse('2026-09-01 08:00:00', 'UTC'));
        $sender = $this->addMailbox('invest'.Str::random(4).'@invest.test');

        $now = Carbon::parse('2026-10-07 08:00:00', 'UTC');           // Wednesday 10:00 Berlin, 13:00 Tashkent
        Carbon::setTestNow($now);
        $this->approved();
        $this->assertSame(['sent' => 1], app(SendDispatcher::class)->run($now));

        $sender = $sender->fresh();
        $this->assertSame('2026-10-07', $sender->warmup_started_on?->toDateString());
        $this->assertSame(10, $sender->capOn(Carbon::parse('2026-10-13')));
        $this->assertSame(20, $sender->capOn(Carbon::parse('2026-10-14')));

        // Later letters do not move the start.
        Cache::flush();
        $this->approved();
        app(SendDispatcher::class)->run($now->copy()->addDays(8));
        $this->assertSame('2026-10-07', $sender->fresh()->warmup_started_on?->toDateString());
    }

    public function test_the_start_day_is_the_tashkent_calendar_day(): void
    {
        config(['outreach.send.mode' => 'live']);
        $this->country('XA')->forceFill(['timezone' => 'America/New_York'])->save();
        $sender = $this->addMailbox('invest'.Str::random(4).'@invest.test');

        // Tuesday 19:30 UTC = 15:30 in New York (inside its window) = Wednesday 00:30 in Tashkent.
        $now = Carbon::parse('2026-10-06 19:30:00', 'UTC');
        Carbon::setTestNow($now);
        $this->approved();
        $this->assertSame(['sent' => 1], app(SendDispatcher::class)->run($now));

        $this->assertSame('2026-10-07', $sender->fresh()->warmup_started_on?->toDateString());
    }

    public function test_test_mode_letters_do_not_start_the_warmup(): void
    {
        config(['outreach.send.mode' => 'test', 'outreach.send.test_recipient' => 'qa@example.test']);
        $now = Carbon::parse('2026-10-07 08:00:00', 'UTC');
        Carbon::setTestNow($now);
        $sender = $this->addMailbox('invest'.Str::random(4).'@invest.test');
        $this->approved();

        $this->assertSame(['sent' => 1], app(SendDispatcher::class)->run($now));

        $this->assertNull($sender->fresh()->warmup_started_on);
    }

    public function test_cap_before_the_start_is_bounded_by_the_mailbox_maximum(): void
    {
        $this->assertSame(10, (new Sender(['daily_cap_max' => 40]))->capOn(Carbon::parse('2026-10-07')));
        $this->assertSame(5, (new Sender(['daily_cap_max' => 5]))->capOn(Carbon::parse('2026-10-07')));
    }
}
