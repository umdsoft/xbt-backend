<?php

declare(strict_types=1);

namespace App\Domains\Advisor\Outreach\Services\Sending;

use App\Domains\Advisor\Outreach\Models\Sender;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * How fast letters may go out right now.
 *
 * `outreach.send.hourly_cap`:
 *  - a number: at most that many letters in any 60 minutes; the gap between
 *    two letters of one mailbox is random within spacing_min..spacing_max;
 *  - "auto": the day's warm-up capacity spread over the sending window with
 *    20% headroom (never below `hourly_min`, default 20), and the gap follows
 *    that pace (average 3600 s × mailboxes / hourly cap, ±30% so it looks human);
 *  - 0 / empty: no hourly cap.
 *
 * So the 4-week ramp (100 → 300 → 600 → 1000 a day) needs no manual changes:
 * each day's letters spread evenly over the window, which receivers treat as
 * normal traffic rather than a burst.
 */
class SendPace
{
    public const MIN_AUTO_HOURLY = 20;

    private const JITTER = 0.3;

    /** outreach:send-due runs once a minute. */
    private const TICK_SECONDS = 60;

    public function hourlyCap(Carbon $now): ?int
    {
        $setting = strtolower(trim((string) config('outreach.send.hourly_cap', '0')));

        if ($setting === 'auto') {
            $hours = (bool) config('outreach.send.always_open', false)
                ? 24
                : max(1, (int) config('outreach.send.window_end_hour', 16) - (int) config('outreach.send.window_start_hour', 9));

            // ceil(daily / hours × 1.2) in integers (6/5), so 1000 over 24 h is exactly 50.
            $numerator = $this->dailyCapacity($now) * 6;
            $denominator = $hours * 5;

            $floor = max(1, (int) config('outreach.send.hourly_min', self::MIN_AUTO_HOURLY));

            return max($floor, intdiv($numerator + $denominator - 1, $denominator));
        }

        $cap = (int) $setting;

        return $cap > 0 ? $cap : null;
    }

    /** Seconds one mailbox rests after a letter. */
    public function gapSeconds(Carbon $now): int
    {
        if (strtolower(trim((string) config('outreach.send.hourly_cap', '0'))) !== 'auto') {
            return random_int((int) config('outreach.send.spacing_min', 180), (int) config('outreach.send.spacing_max', 420));
        }

        $mailboxes = max(1, $this->usable()->count());
        $interval = 3600 * $mailboxes / max(1, (int) $this->hourlyCap($now));

        // Faster than one letter a minute per mailbox: any rest would let a
        // mailbox send only once per tick. The per-run batch and the hourly
        // cap pace the letters instead.
        if ($interval < self::TICK_SECONDS) {
            return 0;
        }

        // The dispatcher looks once a minute, so a rest ending at 10:01:30
        // really ends at 10:02: rounding up adds half a tick on average.
        // Taking it off keeps the real average gap on the hourly pace.
        $halfTick = intdiv(self::TICK_SECONDS, 2);
        $low = max(0, (int) floor($interval * (1 - self::JITTER)) - $halfTick);
        $high = max($low, (int) ceil($interval * (1 + self::JITTER)) - $halfTick);

        return random_int($low, $high);
    }

    /** Sum of today's warm-up caps of usable mailboxes. */
    public function dailyCapacity(Carbon $now): int
    {
        $day = $now->copy()->setTimezone((string) config('outreach.send.cap_timezone', 'Asia/Tashkent'))->startOfDay();

        return (int) $this->usable()->sum(fn (Sender $s): int => $s->capOn($day));
    }

    /** @return Collection<int, Sender> */
    private function usable()
    {
        return Sender::query()->get()->filter(fn (Sender $s): bool => $s->isUsable())->values();
    }
}
