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
    /**
     * The run lock: longer than the longest run can take (20 site reads of 30 s with a 120 s node call each, 20
     * drafts of 120 s, DNS lookups outside the read budget), so a slow run never outlives it.
     */
    public const RUN_LOCK_SECONDS = 120 * 60;

    /**
     * Normal runs take minutes. A run that started longer ago than this without finishing, or no finished run for
     * this long, means the pipeline may stand still (a killed run, a stuck scheduler or lock).
     */
    public const STUCK_AFTER_SECONDS = 45 * 60;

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

    /** A run starts: the previous run's record, notes included, is replaced. */
    public function runStarted(Carbon $now): void
    {
        $this->write(self::RUN_KEY, [
            'started_at' => $now->toIso8601String(), 'finished_at' => null, 'outcome' => null,
            'sites_unreachable' => null, 'systemic_error' => null, 'skipped_at' => null,
        ], $now);
    }

    /** A run could not start because another one held the lock. */
    public function runSkipped(Carbon $now): void
    {
        $this->write(self::RUN_KEY, ['skipped_at' => $now->toIso8601String()] + ($this->run() ?? []), $now);
    }

    /** @param  string  $outcome  ok | node_down | error */
    public function runFinished(string $outcome, Carbon $now): void
    {
        $this->write(self::RUN_KEY, ['finished_at' => $now->toIso8601String(), 'outcome' => $outcome] + ($this->run() ?? []), $now);
    }

    /**
     * The facts step stopped because site reads failed at the network level (FailureStreak): a note on the
     * current run, cleared when the next run starts.
     */
    public function recordSitesUnreachable(string $note, Carbon $now): void
    {
        $this->write(self::RUN_KEY, ['sites_unreachable' => mb_substr($note, 0, 300)] + ($this->run() ?? []), $now);
    }

    /** A step stopped after unexpected errors in a row (FailureStreak): a note on the current run. */
    public function recordSystemicError(string $note, Carbon $now): void
    {
        $this->write(self::RUN_KEY, ['systemic_error' => mb_substr($note, 0, 300)] + ($this->run() ?? []), $now);
    }

    /** @return array<string, mixed>|null the last run: started_at, finished_at, outcome, sites_unreachable, systemic_error, skipped_at */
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
