<?php

declare(strict_types=1);

namespace App\Domains\Advisor\Outreach\Services\Pipeline;

use App\Domains\Advisor\Outreach\Models\Company;
use App\Domains\Advisor\Outreach\Services\AuditLogger;
use App\Domains\Advisor\Outreach\Support\Actor;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * A pipeline step that failed on one lead (final review I2, I3; an AI-node outage is not one: NodeOutageCheck). The lead keeps a short reason, and
 * pipeline_tried_at puts it behind the leads no step failed on (PipelineQueries::inTurn), so one failing lead is
 * never the first pick of every run. The failure counts in pipeline_errors (rejected sentences count in
 * pipeline_attempts instead): at MAX_ERRORS the lead is parked for a person, like any other park. Every write is
 * audited as the system.
 *
 * The lead is written by query, not through the model: after an error inside a rolled-back transaction the
 * model may still hold the unsaved change that failed. Times go through the model's date format, which keeps the
 * UTC offset (WritesTimezoneOffset).
 */
final class LeadFailures
{
    /** Errors of one lead before it is parked. */
    public const MAX_ERRORS = 3;

    private const MESSAGE = 120;

    public function __construct(private readonly AuditLogger $audit) {}

    /** "RuntimeException: boom": the class and the first line of the message, never a trace. */
    public static function describe(Throwable $e): string
    {
        $line = trim(strtok($e->getMessage(), "\r\n") ?: '');

        return class_basename($e).($line !== '' ? ': '.mb_substr($line, 0, self::MESSAGE) : '');
    }

    /**
     * @param  string  $error  short, e.g. "error: RuntimeException: boom" or "site_unreachable: …"
     * @param  bool  $counts  false for a failure with a common cause (FailureStreak): the lead only goes behind
     *                        the others; no error is counted and its pipeline_error stays
     * @return bool whether this was the last error and the lead is now parked
     */
    public function failed(Company $company, string $step, string $error, bool $counts = true): bool
    {
        $reason = mb_substr("{$step}: {$error}", 0, 300);
        if (! $counts) {
            $this->rotate($company, $step, $reason);

            return false;
        }

        return DB::connection('advisor')->transaction(function () use ($company, $step, $reason): bool {
            $errors = (int) Company::query()->whereKey($company->id)->lockForUpdate()->value('pipeline_errors') + 1;
            $park = $errors >= self::MAX_ERRORS;
            $now = $company->fromDateTime(now());
            Company::query()->whereKey($company->id)->update([
                'pipeline_errors' => $errors, 'pipeline_error' => $reason, 'pipeline_tried_at' => $now,
            ] + ($park ? ['pipeline_parked_at' => $now] : []));
            $this->audit->log(Actor::system(), 'pipeline.failed', 'company', $company->id, [
                'step' => $step, 'error' => $reason, 'errors' => $errors, 'counted' => true, 'parked' => $park,
            ]);
            if ($park) {
                $this->audit->log(Actor::system(), 'pipeline.parked', 'company', $company->id, ['reason' => $reason]);
            }

            return $park;
        });
    }

    private function rotate(Company $company, string $step, string $reason): void
    {
        DB::connection('advisor')->transaction(function () use ($company, $step, $reason): void {
            $errors = (int) Company::query()->whereKey($company->id)->lockForUpdate()->value('pipeline_errors');
            Company::query()->whereKey($company->id)->update(['pipeline_tried_at' => $company->fromDateTime(now())]);
            $this->audit->log(Actor::system(), 'pipeline.failed', 'company', $company->id, [
                'step' => $step, 'error' => $reason, 'errors' => $errors, 'counted' => false, 'parked' => false,
            ]);
        });
    }
}
