<?php

declare(strict_types=1);

namespace App\Domains\Advisor\Outreach\Services\Pipeline;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Last known state of the AI-node and of the last pipeline run, shown on the
 * Sending page. Stored next to the sending switches in outreach_send_state
 * (like ProviderHolds).
 */
final class PipelineHealth
{
    private const KEY = 'pipeline_ai_node';

    private const RUN_KEY = 'pipeline_run';

    public function recordOk(Carbon $now): void
    {
        $this->write(self::KEY, ['ok' => true, 'at' => $now->toIso8601String(), 'error' => null, 'last_ok_at' => $now->toIso8601String()], $now);
    }

    public function recordDown(string $error, Carbon $now): void
    {
        $this->write(self::KEY, [
            'ok' => false,
            'at' => $now->toIso8601String(),
            'error' => mb_substr($error, 0, 300),
            'last_ok_at' => $this->get()['last_ok_at'] ?? null,
        ], $now);
    }

    /** @return array{ok: bool, at: string, error: ?string, last_ok_at: ?string}|null */
    public function get(): ?array
    {
        return $this->read(self::KEY);
    }

    /**
     * The facts step stopped because site reads failed at the network level (UnreachableStreak): a note on the
     * current run, cleared when the next run starts.
     */
    public function recordSitesUnreachable(string $note, Carbon $now): void
    {
        $this->write(self::RUN_KEY, ['sites_unreachable' => mb_substr($note, 0, 300)] + ($this->run() ?? []), $now);
    }

    /** @return array<string, mixed>|null the last run: sites_unreachable (a note or null) */
    public function run(): ?array
    {
        return $this->read(self::RUN_KEY);
    }

    /** @return array<string, mixed>|null */
    private function read(string $key): ?array
    {
        $raw = DB::connection('advisor')->table('outreach_send_state')->where('key', $key)->value('value');
        $value = $raw === null ? null : json_decode((string) $raw, true);

        return is_array($value) ? $value : null;
    }

    /** @param  array<string, mixed>  $value */
    private function write(string $key, array $value, Carbon $now): void
    {
        DB::connection('advisor')->table('outreach_send_state')->updateOrInsert(
            ['key' => $key],
            ['value' => json_encode($value), 'updated_at' => $now->toIso8601String()],
        );
    }
}
