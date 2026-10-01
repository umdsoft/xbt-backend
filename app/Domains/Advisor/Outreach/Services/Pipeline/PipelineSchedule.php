<?php

declare(strict_types=1);

namespace App\Domains\Advisor\Outreach\Services\Pipeline;

/**
 * How often `outreach:pipeline` runs (config outreach.pipeline.every_minutes; owner decision 2026-10-01: every
 * 2 hours). The same number sets when the Sending page calls a quiet pipeline stuck (PipelineStatus), so the two
 * can never disagree.
 */
final class PipelineSchedule
{
    /** Never more often than this: a run reads sites and calls the AI node. */
    private const MIN_MINUTES = 5;

    public static function minutes(): int
    {
        return max(self::MIN_MINUTES, (int) config('outreach.pipeline.every_minutes', 120));
    }

    /** Cron expression for an interval: "*\/m * * * *" under an hour, "0 *\/h * * *" from an hour up. */
    public static function cron(int $minutes): string
    {
        $minutes = max(self::MIN_MINUTES, $minutes);
        if ($minutes < 60) {
            return "*/{$minutes} * * * *";
        }
        $hours = intdiv($minutes, 60);

        return $hours === 1 ? '0 * * * *' : "0 */{$hours} * * *";
    }
}
