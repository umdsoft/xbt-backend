<?php

declare(strict_types=1);

namespace App\Domains\Advisor\Outreach\Services\Sending;

use App\Domains\Advisor\Outreach\Models\Sender;
use App\Domains\Advisor\Outreach\Services\AuditLogger;
use App\Domains\Advisor\Outreach\Support\Actor;
use Illuminate\Support\Carbon;

/**
 * Owner rule (2026-10-10): when a NEW policy-block provider hold appears while
 * the mailbox that sent the refused letter is still warming up, its current
 * level is held for 48 h instead of climbing into the block.
 *
 * Mechanism: `warmup_started_on` moves Sender::WARMUP_HOLD_DAYS later, which
 * delays the rest of the ramp; `warmup_held_at` keeps the hold day's level on
 * that day and the next (Sender::capOn), so today's cap never drops. At most
 * once per 48 h, never after the ramp has finished. The ramp's numbers are
 * not changed.
 */
final class WarmupHold
{
    public const HOURS = Sender::WARMUP_HOLD_DAYS * 24;

    public function __construct(
        private readonly AuditLogger $audit,
        private readonly SenderPool $pool,
    ) {}

    /** Returns whether the mailbox's warm-up was held. */
    public function apply(?string $senderId, string $provider, string $reason, Carbon $now): bool
    {
        $sender = $senderId === null ? null : Sender::query()->whereKey($senderId)->lockForUpdate()->first();
        $day = $this->pool->day($now);

        if ($sender === null || ! $sender->isWarmingUp($day) || $this->heldRecently($sender, $now)) {
            return false;
        }

        $cap = $sender->capOn($day);
        $from = $sender->warmup_started_on->toDateString();
        $to = $sender->warmup_started_on->copy()->addDays(Sender::WARMUP_HOLD_DAYS)->toDateString();
        $sender->forceFill(['warmup_started_on' => $to, 'warmup_held_at' => $now])->save();

        $this->audit->log(Actor::system(), 'sender.warmup_held', 'sender', $sender->id, [
            'provider' => $provider,
            'family' => ProviderFamily::of($provider),
            'reason' => $reason,
            'hours' => self::HOURS,
            'cap' => $cap,
            'warmup_started_on' => ['from' => $from, 'to' => $to],
        ]);

        return true;
    }

    private function heldRecently(Sender $sender, Carbon $now): bool
    {
        return $sender->warmup_held_at !== null && $sender->warmup_held_at->greaterThan($now->copy()->subHours(self::HOURS));
    }
}
