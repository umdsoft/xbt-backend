<?php

declare(strict_types=1);

namespace App\Domains\Advisor\Outreach\Services\Pipeline;

use App\Domains\Advisor\Outreach\Services\AuditLogger;
use App\Domains\Advisor\Outreach\Support\Actor;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;

/**
 * A person's «Хат тайёрлаш» request (owner decision 2026-10-03): the button on the Kanban column «Текширилди» asks
 * the local-AI pipeline to work through every verified lead now instead of at its next 2-hour run.
 *
 * The request is a cache entry. `outreach:pipeline --requested` (every minute) runs the ordinary pipeline while it
 * is open — the same steps, guards and run lock as the scheduled run, so nothing is ever approved or sent — and
 * keeps it open while letters are still to be drafted and a run made progress. It closes with a reason a person can
 * read: done, nothing left to do, stalled, the AI node down, the draft limit reached or the pipeline switched off.
 * An open request that nobody finishes (a stopped scheduler) expires after OPEN_TTL.
 */
final class PipelineRequest
{
    private const OPEN = 'outreach:pipeline:request';

    private const LAST = 'outreach:pipeline:request:last';

    private const OPEN_TTL = 6 * 3600;

    private const LAST_TTL = 7 * 86400;

    /** Why a request closed. */
    public const DONE = 'done';

    public const STALLED = 'stalled';

    public const NODE_DOWN = 'node_down';

    public const LIMIT = 'limit';

    public const DISABLED = 'disabled';

    public function __construct(private readonly AuditLogger $audit) {}

    /**
     * Opens a request, or returns the one already open (pressing twice starts nothing twice).
     *
     * @return array<string, mixed> the open request
     */
    public function open(Actor $actor, Carbon $now): array
    {
        $current = $this->current();
        if ($current !== null) {
            return $current;
        }
        $request = [
            'requested_at' => $now->toIso8601String(),
            'requested_by' => $actor->userId(),
            'runs' => 0,
            'facts' => 0,
            'drafted' => 0,
            'last_run_at' => null,
        ];
        Cache::put(self::OPEN, $request, self::OPEN_TTL);
        $this->audit->log($actor, 'pipeline.requested', 'pipeline', null, []);

        return $request;
    }

    /** @return array<string, mixed>|null */
    public function current(): ?array
    {
        $request = Cache::get(self::OPEN);

        return is_array($request) ? $request : null;
    }

    /** @return array<string, mixed>|null the request that closed last, with its reason */
    public function last(): ?array
    {
        $request = Cache::get(self::LAST);

        return is_array($request) ? $request : null;
    }

    /** Adds one run's work to the open request. */
    public function progress(int $facts, int $drafted, Carbon $now): void
    {
        $current = $this->current();
        if ($current === null) {
            return;
        }
        $current['runs'] = (int) $current['runs'] + 1;
        $current['facts'] = (int) $current['facts'] + $facts;
        $current['drafted'] = (int) $current['drafted'] + $drafted;
        $current['last_run_at'] = $now->toIso8601String();
        Cache::put(self::OPEN, $current, self::OPEN_TTL);
    }

    /** Closes the open request with its reason; what is still waiting is recorded for the person who asked. */
    public function close(string $reason, Carbon $now, array $remaining = []): void
    {
        $current = $this->current();
        if ($current === null) {
            return;
        }
        Cache::put(self::LAST, $current + [
            'finished_at' => $now->toIso8601String(),
            'reason' => $reason,
            'remaining' => $remaining,
        ], self::LAST_TTL);
        Cache::forget(self::OPEN);
    }
}
