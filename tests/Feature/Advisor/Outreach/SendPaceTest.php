<?php

declare(strict_types=1);

namespace Tests\Feature\Advisor\Outreach;

use App\Domains\Advisor\Outreach\Models\Sender;
use App\Domains\Advisor\Outreach\Services\Sending\SendPace;
use App\Domains\Advisor\Outreach\Services\Sending\SendWindow;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

/**
 * Automatic pacing (owner decision 2026-09-28: ramp to 1000/day in 4 weeks on
 * one Mailcow IP): the hourly cap and the gap between letters follow the
 * day's warm-up capacity, so the day's letters spread evenly over the window.
 */
class SendPaceTest extends OutreachTestCase
{
    private Carbon $now;

    protected function setUp(): void
    {
        parent::setUp();
        $this->now = Carbon::parse('2026-10-07 08:00:00', 'UTC');
        Carbon::setTestNow($this->now);
        Sender::query()->update(['active' => false]);
        config([
            'outreach.send.hourly_cap' => 'auto',
            'outreach.send.window_start_hour' => 8,
            'outreach.send.window_end_hour' => 18,
            'outreach.send.warmup' => [100, 300, 600],
            'outreach.send.spacing_min' => 120,
            'outreach.send.spacing_max' => 240,
        ]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function mailbox(string $warmupStartedOn, int $cap = 1000): Sender
    {
        return Sender::query()->create([
            'email' => 'pace'.Str::random(5).'@invest.test', 'mailer' => 'outreach', 'display_name' => 'Pace',
            'warmup_started_on' => $warmupStartedOn, 'daily_cap_max' => $cap, 'active' => true,
        ]);
    }

    public function test_hourly_cap_follows_the_days_capacity(): void
    {
        $pace = app(SendPace::class);

        $this->mailbox('2026-10-06');                           // warm-up week 1: 100/day
        $this->assertSame(20, $pace->hourlyCap($this->now), 'never below 20 an hour');

        Sender::query()->update(['warmup_started_on' => '2026-09-29']);   // week 2: 300/day
        $this->assertSame(36, $pace->hourlyCap($this->now), '300 over 10 h, 20% headroom');

        Sender::query()->update(['warmup_started_on' => '2026-09-01']);   // past the ramp: 1000/day
        $this->assertSame(120, $pace->hourlyCap($this->now));
    }

    public function test_warm_up_steps_can_be_shorter_than_a_week(): void
    {
        // Owner 2026-09-28: 1000 a day from 10 October, so 3-day steps.
        config(['outreach.send.warmup' => [100, 300, 500, 700], 'outreach.send.warmup_step_days' => 3]);
        $box = $this->mailbox('2026-09-28');
        $cap = fn (string $day): int => $box->capOn(Carbon::parse($day, 'Asia/Tashkent'));

        $this->assertSame(100, $cap('2026-09-30'));
        $this->assertSame(300, $cap('2026-10-01'));
        $this->assertSame(500, $cap('2026-10-06'));
        $this->assertSame(700, $cap('2026-10-09'));
        $this->assertSame(1000, $cap('2026-10-10'));
        $this->assertSame(1000, $cap('2026-10-12'));
    }

    public function test_always_open_sends_around_the_clock_and_spreads_over_24_hours(): void
    {
        // Owner 2026-09-28: no weekends or business hours, 24/7 by our time.
        config(['outreach.send.always_open' => true]);
        $this->mailbox('2026-09-01');                            // 1000 a day

        $sundayNight = Carbon::parse('2026-10-11 03:00', 'Europe/Istanbul');
        $this->assertTrue(app(SendWindow::class)->isOpen('Europe/Istanbul', $sundayNight));
        $this->assertSame(50, app(SendPace::class)->hourlyCap($this->now), '1000 over 24 h, 20% headroom');

        config(['outreach.send.always_open' => false]);
        $this->assertFalse(app(SendWindow::class)->isOpen('Europe/Istanbul', $sundayNight));
    }

    public function test_the_hourly_floor_is_configurable(): void
    {
        // Owner 2026-09-29: at least 40 an hour; bigger days still pace higher.
        config(['outreach.send.hourly_min' => 40]);
        $pace = app(SendPace::class);

        $this->mailbox('2026-09-29');                           // 300/day over 10 h -> 36
        $this->assertSame(40, $pace->hourlyCap($this->now));

        Sender::query()->update(['warmup_started_on' => '2026-09-01']);   // 1000/day -> 120
        $this->assertSame(120, $pace->hourlyCap($this->now));
    }

    public function test_real_gap_on_minute_ticks_matches_the_hourly_pace(): void
    {
        // The dispatcher looks once a minute: a mailbox rested until 10:01:30
        // sends at 10:02. The real gap is the rest rounded up to whole minutes,
        // and its average must stay on the hourly pace (40 an hour = 90 s).
        config(['outreach.send.always_open' => true, 'outreach.send.hourly_min' => 40]);
        $this->mailbox('2026-09-29');                           // 300/day over 24 h -> floor 40
        $this->assertRealGapAverages(90);

        config(['outreach.send.hourly_min' => 20]);             // 20 an hour = 180 s
        $this->assertRealGapAverages(180);
    }

    public function test_faster_than_one_a_minute_leaves_pacing_to_the_batch_and_the_hourly_cap(): void
    {
        // Owner 2026-10-12: as fast as the day's cap allows. At 150 an hour the
        // interval is 24 s, shorter than the minute tick: a rest would let only
        // one letter out per tick (about 60 an hour). The per-run batch and the
        // hourly cap do the pacing instead.
        config(['outreach.send.always_open' => true, 'outreach.send.hourly_min' => 150]);
        $this->mailbox('2026-09-29');
        $pace = app(SendPace::class);

        $this->assertSame(150, $pace->hourlyCap($this->now));
        foreach (range(1, 200) as $_) {
            $this->assertSame(0, $pace->gapSeconds($this->now));
        }
    }

    private function assertRealGapAverages(int $seconds): void
    {
        $pace = app(SendPace::class);
        $samples = 2000;
        $total = 0;
        foreach (range(1, $samples) as $_) {
            $gap = $pace->gapSeconds($this->now);
            $this->assertGreaterThanOrEqual(0, $gap);
            $this->assertLessThanOrEqual((int) ceil($seconds * 1.3), $gap);
            $total += (int) ceil($gap / 60) * 60;
        }

        $this->assertEqualsWithDelta($seconds, $total / $samples, $seconds * 0.07);
    }

    public function test_a_fixed_cap_keeps_the_configured_spacing(): void
    {
        config(['outreach.send.hourly_cap' => 20]);
        $this->mailbox('2026-09-29');
        $pace = app(SendPace::class);

        $this->assertSame(20, $pace->hourlyCap($this->now));
        $gap = $pace->gapSeconds($this->now);
        $this->assertTrue($gap >= 120 && $gap <= 240);

        config(['outreach.send.hourly_cap' => 0]);
        $this->assertNull($pace->hourlyCap($this->now), '0 = no hourly cap');
    }
}
