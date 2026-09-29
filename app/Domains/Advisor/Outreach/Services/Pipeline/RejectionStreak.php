<?php

declare(strict_types=1);

namespace App\Domains\Advisor\Outreach\Services\Pipeline;

use Illuminate\Support\Carbon;
use Throwable;

/**
 * Refusals (AiNodeRejected) of the AI-node in a row within one run. One
 * refusal is that lead's problem; LIMIT in a row means the node or the request
 * contract is broken, so the run stops like on an outage and the Sending page
 * shows it. One instance per step run.
 */
final class RejectionStreak
{
    public const LIMIT = 5;

    private int $count = 0;

    public function __construct(private readonly PipelineHealth $health) {}

    /** @throws AiNodeUnavailable on the LIMIT-th refusal in a row, before that lead is touched */
    public function rejected(): void
    {
        if (++$this->count < self::LIMIT) {
            return;
        }

        $error = 'the AI-node rejected '.self::LIMIT.' requests in a row — check the node/contract';
        try {
            $this->health->recordDown($error, Carbon::now());
        } catch (Throwable $e) {
            report($e); // health is a side record; the run still stops
        }
        throw new AiNodeUnavailable($error, systemic: true);
    }

    /** Any answer that is not a refusal ends the streak. */
    public function answered(): void
    {
        $this->count = 0;
    }
}
