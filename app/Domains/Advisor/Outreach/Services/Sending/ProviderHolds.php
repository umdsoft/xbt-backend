<?php

declare(strict_types=1);

namespace App\Domains\Advisor\Outreach\Services\Sending;

use App\Domains\Advisor\Outreach\Services\AuditLogger;
use App\Domains\Advisor\Outreach\Support\Actor;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Mail providers that refused our server recently (a 5.7.x policy bounce).
 * Their customers wait for HOURS; everyone else is still mailed, so one
 * provider's block never stops the whole campaign.
 *
 * Stored next to the global switches in outreach_send_state, key
 * `provider_holds`: {provider: {until, reason, at}}.
 */
final class ProviderHolds
{
    public const HOURS = 24;

    private const KEY = 'provider_holds';

    public function __construct(private readonly AuditLogger $audit) {}

    /** @return array<string, array{until: string, reason: string, at: string}> holds still in force */
    public function active(Carbon $now): array
    {
        return array_filter($this->read(), static fn (array $h): bool => Carbon::parse($h['until'])->greaterThan($now));
    }

    public function isHeld(string $provider, Carbon $now): bool
    {
        return array_key_exists($provider, $this->active($now));
    }

    /** Hold (or extend) one provider for HOURS. */
    public function hold(string $provider, string $reason, Carbon $now): void
    {
        $holds = $this->active($now);
        $isNew = ! array_key_exists($provider, $holds);
        $holds[$provider] = ['until' => $now->copy()->addHours(self::HOURS)->toIso8601String(), 'reason' => $reason, 'at' => $now->toIso8601String()];

        DB::connection('advisor')->table('outreach_send_state')->updateOrInsert(
            ['key' => self::KEY],
            ['value' => json_encode($holds), 'updated_at' => $now->toIso8601String()],
        );
        if ($isNew) {
            $this->audit->log(Actor::system(), 'send.provider_held', 'send_state', $provider, ['reason' => $reason, 'hours' => self::HOURS]);
        }
    }

    /** @return array<string, array{until: string, reason: string, at: string}> */
    private function read(): array
    {
        $raw = DB::connection('advisor')->table('outreach_send_state')->where('key', self::KEY)->value('value');
        $value = $raw === null ? [] : json_decode((string) $raw, true);

        return is_array($value) ? array_filter($value, static fn ($h): bool => is_array($h) && isset($h['until'])) : [];
    }
}
