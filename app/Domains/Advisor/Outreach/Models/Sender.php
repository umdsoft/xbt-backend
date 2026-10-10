<?php

declare(strict_types=1);

namespace App\Domains\Advisor\Outreach\Models;

use App\Domains\Advisor\Outreach\Models\Concerns\WritesTimezoneOffset;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * One sender mailbox of the pool (PLAN-send.md §1a). Only state lives here;
 * SMTP host/login/password belong to the Laravel mailer named in `mailer`,
 * configured from .env.
 *
 * `warmup_started_on` is NULL until the mailbox sends its first live letter.
 * `warmup_held_at` is when the last warm-up hold began (WarmupHold).
 */
class Sender extends Model
{
    use HasUuids;
    use WritesTimezoneOffset;

    protected $connection = 'advisor';

    protected $table = 'outreach_senders';

    protected $fillable = [
        'email', 'mailer', 'display_name', 'warmup_started_on', 'daily_cap_max', 'active', 'paused_at', 'paused_reason',
    ];

    /** Days a warm-up hold (WarmupHold) moves the start: the level of the hold day is kept for 48 h. */
    public const WARMUP_HOLD_DAYS = 2;

    protected $casts = [
        'warmup_started_on' => 'date',
        'warmup_held_at' => 'datetime',
        'daily_cap_max' => 'integer',
        'active' => 'boolean',
        'paused_at' => 'datetime',
    ];

    public function isUsable(): bool
    {
        return $this->active && $this->paused_at === null;
    }

    /**
     * Letters this mailbox may send on `$day`: the warm-up ramp from
     * config('outreach.send.warmup') week by week, then daily_cap_max.
     *
     * The ramp counts from the mailbox's first live letter
     * (`warmup_started_on`, filled in by LetterSender). Until then the
     * mailbox is in its first warm-up week.
     */
    public function capOn(Carbon $day): int
    {
        $ramp = (array) config('outreach.send.warmup', [10, 20, 30]);

        if ($this->warmup_started_on === null) {
            return min($this->daily_cap_max, (int) ($ramp[0] ?? $this->daily_cap_max));
        }

        // Compare calendar dates only: `$day` is a local (Tashkent) day, the
        // column is a plain date — mixing their time zones shifts the ramp.
        $today = Carbon::parse($day->toDateString(), 'UTC');
        $start = Carbon::parse($this->warmup_started_on->toDateString(), 'UTC');

        $days = (int) $start->diffInDays($today) + $this->holdDaysNotYetWaited($today);
        if ($days < 0) {
            return 0;
        }

        // One ramp step per `warmup_step_days` days (a week by default).
        $step = intdiv($days, max(1, (int) config('outreach.send.warmup_step_days', 7)));

        return min($this->daily_cap_max, (int) ($ramp[$step] ?? $this->daily_cap_max));
    }

    /** Still climbing the ramp on `$day`: its cap will grow later, so a hold has something to hold. */
    public function isWarmingUp(Carbon $day): bool
    {
        return $this->warmup_started_on !== null && $this->capOn($day) < $this->daily_cap_max;
    }

    /**
     * A warm-up hold moved the start WARMUP_HOLD_DAYS later. On the hold day
     * and the next one the moved start alone would put the cap BELOW the level
     * the mailbox had when the hold began; the days of the hold not yet waited
     * out are added back, so those days keep exactly that level. Days before
     * the hold get the whole shift back (their original ramp).
     */
    private function holdDaysNotYetWaited(Carbon $today): int
    {
        if ($this->warmup_held_at === null) {
            return 0;
        }
        $heldOn = $this->warmup_held_at->copy()->setTimezone((string) config('outreach.send.cap_timezone', 'Asia/Tashkent'))->toDateString();
        $sinceHold = (int) Carbon::parse($heldOn, 'UTC')->diffInDays($today);

        return max(0, self::WARMUP_HOLD_DAYS - max(0, $sinceHold));
    }

    /**
     * Start the warm-up clock on `$day` unless it already runs. A conditional
     * update, so two workers sending the first letters at once agree. A new
     * ramp forgets any earlier warm-up hold.
     */
    public static function startWarmup(string $senderId, Carbon $day): void
    {
        self::query()->whereKey($senderId)->whereNull('warmup_started_on')
            ->update(['warmup_started_on' => $day->toDateString(), 'warmup_held_at' => null]);
    }
}
