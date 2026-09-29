<?php

declare(strict_types=1);

namespace App\Domains\Advisor\Outreach\Services\Pipeline;

use App\Domains\Advisor\Outreach\Models\Company;
use Closure;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Lead failures in a row that may have one common cause instead of being the leads' own (final-fix brief 2,
 * minor 1): unreachable sites (the server's internet access or DNS) or unexpected errors (a bug). A failed lead is
 * held, not counted at once. LIMIT in a row means a common cause: the step stops, the cause is logged and noted
 * on the Sending page, and the held leads only go behind the others (pipeline_tried_at), no error counted. A
 * success in between, or the end of the step without a trip, shows they were the leads' own: they are counted
 * then. One instance per kind and step run.
 */
final class FailureStreak
{
    public const LIMIT = 3;

    /** @var array<int, array{0: Company, 1: string}> */
    private array $held = [];

    private bool $tripped = false;

    /** @param  Closure(string): void  $onTrip  notes the common cause, given the last error */
    public function __construct(
        private readonly LeadFailures $failures,
        private readonly string $step,
        private readonly Closure $onTrip,
    ) {}

    /** Site reads that failed at the network level (SiteUnreachable). */
    public static function sites(LeadFailures $failures, PipelineHealth $health): self
    {
        return new self($failures, 'facts', static function (string $error) use ($health): void {
            Log::warning('outreach.pipeline.sites_unreachable', ['error' => $error]);
            self::note(fn () => $health->recordSitesUnreachable(
                'site reads failed '.self::LIMIT." times in a row at the network level (last: {$error}) — check the server's internet access and DNS",
                Carbon::now(),
            ));
        });
    }

    /** Unexpected exceptions of one step. */
    public static function errors(LeadFailures $failures, PipelineHealth $health, string $step): self
    {
        return new self($failures, $step, static function (string $error) use ($health, $step): void {
            Log::warning('outreach.pipeline.systemic_error', ['step' => $step, 'error' => $error]);
            self::note(fn () => $health->recordSystemicError(
                "systemic error: the {$step} step failed ".self::LIMIT." times in a row ({$error})",
                Carbon::now(),
            ));
        });
    }

    public function failed(Company $company, string $error): void
    {
        $this->held[] = [$company, $error];
        if (count($this->held) < self::LIMIT) {
            return;
        }

        $this->tripped = true;
        ($this->onTrip)($error);
        foreach ($this->release() as [$held, $reason]) {
            $this->failures->failed($held, $this->step, $reason, counts: false);
        }
    }

    public function tripped(): bool
    {
        return $this->tripped;
    }

    /**
     * The held failures were the leads' own: count them now.
     *
     * @return int the leads this parked
     */
    public function settle(): int
    {
        $parked = 0;
        foreach ($this->release() as [$held, $reason]) {
            $parked += (int) $this->failures->failed($held, $this->step, $reason);
        }

        return $parked;
    }

    /** @return array<int, array{0: Company, 1: string}> */
    private function release(): array
    {
        $held = $this->held;
        $this->held = [];

        return $held;
    }

    /** Health is a side record: failing to write it must not change what the step does. */
    private static function note(Closure $write): void
    {
        try {
            $write();
        } catch (Throwable $e) {
            report($e);
        }
    }
}
