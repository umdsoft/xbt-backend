<?php

declare(strict_types=1);

namespace App\Domains\Advisor\Outreach\Services\Sending;

use App\Domains\Advisor\Outreach\Services\AuditLogger;
use App\Domains\Advisor\Outreach\Support\Actor;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Mail providers that refused our server recently (a policy bounce).
 * Their customers wait for HOURS; everyone else is still mailed, so one
 * provider's block never stops the whole campaign.
 *
 * A hold is keyed by the provider that refused, and covers its whole
 * ProviderFamily (one reputation system).
 *
 * Stored next to the global switches in outreach_send_state, key
 * `provider_holds`: {provider: {until, reason, at, since}} — `at` is the
 * latest refusal, `since` when the hold began (refusals that only extend a
 * hold keep it; holds stored before 2026-10-10 have no `since`, their `at`
 * stands in).
 */
final class ProviderHolds
{
    public const HOURS = 24;

    public const POLICY_BLOCK = 'policy_block:';

    private const KEY = 'provider_holds';

    public function __construct(private readonly AuditLogger $audit) {}

    /** @return array<string, array{until: string, reason: string, at: string, since?: string}> holds still in force */
    public function active(Carbon $now): array
    {
        return array_filter($this->read(), static fn (array $h): bool => Carbon::parse($h['until'])->greaterThan($now));
    }

    /** Is this provider, or another one of its family, held right now? */
    public function isHeld(string $provider, Carbon $now): bool
    {
        $family = ProviderFamily::of($provider);

        foreach (array_keys($this->active($now)) as $held) {
            if (ProviderFamily::of((string) $held) === $family) {
                return true;
            }
        }

        return false;
    }

    /**
     * Distinct provider families refusing our server right now (active
     * policy-block holds) whose block began after `$after`: what the breaker
     * counts. A family's block began with the earliest of its active holds.
     *
     * @return array<int, string>
     */
    public function blockingFamilies(Carbon $now, ?Carbon $after = null): array
    {
        $began = [];
        foreach ($this->active($now) as $provider => $hold) {
            if (! str_starts_with($hold['reason'], self::POLICY_BLOCK)) {
                continue;
            }
            $family = ProviderFamily::of((string) $provider);
            $since = Carbon::parse($hold['since'] ?? $hold['at']);
            $began[$family] = isset($began[$family]) && $began[$family]->lessThan($since) ? $began[$family] : $since;
        }

        return array_keys(array_filter($began, static fn (Carbon $since): bool => $after === null || $since->greaterThan($after)));
    }

    /** Hold (or extend) one provider for HOURS. */
    public function hold(string $provider, string $reason, Carbon $now): void
    {
        $holds = $this->active($now);
        $current = $holds[$provider] ?? null;
        $holds[$provider] = [
            'until' => $now->copy()->addHours(self::HOURS)->toIso8601String(),
            'reason' => $reason,
            'at' => $now->toIso8601String(),
            'since' => $current['since'] ?? $current['at'] ?? $now->toIso8601String(),
        ];

        DB::connection('advisor')->table('outreach_send_state')->updateOrInsert(
            ['key' => self::KEY],
            ['value' => json_encode($holds), 'updated_at' => $now->toIso8601String()],
        );
        if ($current === null) {
            $this->audit->log(Actor::system(), 'send.provider_held', 'send_state', $provider, [
                'reason' => $reason, 'hours' => self::HOURS, 'family' => ProviderFamily::of($provider),
            ]);
        }
    }

    /** @return array<string, array{until: string, reason: string, at: string, since?: string}> */
    private function read(): array
    {
        $raw = DB::connection('advisor')->table('outreach_send_state')->where('key', self::KEY)->value('value');
        $value = $raw === null ? [] : json_decode((string) $raw, true);

        return is_array($value) ? array_filter($value, static fn ($h): bool => is_array($h) && isset($h['until'])) : [];
    }
}
