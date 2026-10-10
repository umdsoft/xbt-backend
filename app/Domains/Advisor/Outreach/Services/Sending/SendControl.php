<?php

declare(strict_types=1);

namespace App\Domains\Advisor\Outreach\Services\Sending;

use App\Domains\Advisor\Outreach\Models\AuditEntry;
use App\Domains\Advisor\Outreach\Services\AuditLogger;
use App\Domains\Advisor\Outreach\Support\Actor;
use App\Domains\Advisor\Outreach\Support\Stage;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Global sending switches (PLAN-send.md §8):
 *  - pause:   set/cleared by a person in the UI;
 *  - breaker: opened automatically on bad delivery signals, closed only by a person.
 * While either is on, nothing is sent; the queue is kept.
 *
 * `breaker_reset` remembers a person's last breaker reset ({at, by, reason});
 * it is not a switch.
 */
final class SendControl
{
    public const PAUSE = 'pause';

    public const BREAKER = 'breaker';

    public const BREAKER_RESET = 'breaker_reset';

    public function __construct(private readonly AuditLogger $audit) {}

    /** Why sending is stopped right now, or null when it may run. */
    public function stopReason(): ?string
    {
        foreach ([self::BREAKER, self::PAUSE] as $key) {
            if ($this->get($key) !== null) {
                return $key;
            }
        }

        return null;
    }

    /** @return array<string, mixed>|null */
    public function get(string $key): ?array
    {
        $raw = DB::connection('advisor')->table('outreach_send_state')->where('key', $key)->value('value');
        $value = $raw === null ? null : json_decode((string) $raw, true);

        return is_array($value) && $value !== [] ? $value : null;
    }

    /** @param  array<string, mixed>  $details  extra audit context (e.g. which providers refused us) */
    public function stop(Actor $actor, string $key, string $reason, array $details = []): void
    {
        $this->put($key, ['reason' => $reason, 'at' => now()->toIso8601String(), 'by' => $actor->userId() ?? $actor->kind()]);
        $this->audit->log($actor, "send.{$key}_on", 'send_state', $key, ['reason' => $reason] + $details);
    }

    public function clear(Actor $actor, string $key): void
    {
        $cleared = $this->get($key);
        $this->put($key, null);
        if ($key === self::BREAKER && $cleared !== null && $actor->via !== Stage::VIA_SYSTEM) {
            $this->put(self::BREAKER_RESET, ['at' => now()->toIso8601String(), 'by' => $actor->userId() ?? $actor->kind(), 'reason' => $cleared['reason'] ?? null]);
        }
        $this->audit->log($actor, "send.{$key}_off", 'send_state', $key);
    }

    /**
     * When a person last reset the breaker (null: never). The policy-block
     * breaker counts only refusals that began after it: the person has seen
     * the older ones. The system's own reset of the SMTP breaker after its
     * cool-down does not count, nobody looked then. Resets made before this
     * was stored (2026-10-10) are read from the audit trail.
     */
    public function breakerResetAt(): ?Carbon
    {
        $at = $this->get(self::BREAKER_RESET)['at'] ?? AuditEntry::query()
            ->where('entity', 'send_state')->where('entity_id', self::BREAKER)
            ->where('action', 'send.'.self::BREAKER.'_off')->where('via', '!=', Stage::VIA_SYSTEM)
            ->max('created_at');

        return $at === null ? null : Carbon::parse((string) $at);
    }

    /** @param  array<string, mixed>|null  $value */
    private function put(string $key, ?array $value): void
    {
        DB::connection('advisor')->table('outreach_send_state')->updateOrInsert(
            ['key' => $key],
            ['value' => $value === null ? null : json_encode($value), 'updated_at' => now()->toIso8601String()],
        );
    }
}
