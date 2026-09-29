<?php

declare(strict_types=1);

namespace App\Domains\Advisor\Outreach\Services\Pipeline;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Site reads that failed at the network level (SiteUnreachable) in a row within one facts run (final review I3).
 * One is that site's problem; LIMIT in a row means the server cannot reach websites now (its internet access or
 * DNS), so the facts step stops for this run instead of failing every lead, logs it, and the Sending page shows
 * a note. Unlike RejectionStreak it does not stop the draft step: drafting needs the node, not the sites.
 * One instance per step run.
 */
final class UnreachableStreak
{
    public const LIMIT = 3;

    private int $count = 0;

    public function __construct(private readonly PipelineHealth $health) {}

    public function failed(string $error): void
    {
        if (++$this->count !== self::LIMIT) {
            return;
        }

        $note = 'site reads failed '.self::LIMIT.' times in a row at the network level (last: '.$error
            .") — check the server's internet access and DNS";
        Log::warning('outreach.pipeline.sites_unreachable', ['error' => $error]);
        try {
            $this->health->recordSitesUnreachable($note, Carbon::now());
        } catch (Throwable $e) {
            report($e); // health is a side record; the step still stops
        }
    }

    /** Any content outcome (a page, or a site that answered without one) proves the network works. */
    public function reached(): void
    {
        $this->count = 0;
    }

    public function stopped(): bool
    {
        return $this->count >= self::LIMIT;
    }
}
