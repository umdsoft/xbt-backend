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
 * held, not counted at once. A success in between, or the end of the step, shows they were the leads' own: they
 * are counted then. LIMIT in a row:
 * - sites: the canary decides (round 3, C; asked at most once per run). It answers → the leads' own (dead
 *   domains): counted at once, the streak starts again and the step goes on. It does not → a common cause: the
 *   step stops, the cause is logged and noted on the Sending page, and no lead is touched.
 * - errors: a common cause (a bug): the step stops, the cause is noted, and the held leads only go behind the others
 *   (pipeline_tried_at), no error counted.
 * Counting and rotating never throw: each lead has its own try, and a lead whose write failed (a DB error) is held
 * again for the next settle. One instance per kind and step run.
 */
final class FailureStreak
{
    public const LIMIT = 3;

    /** @var array<int, array{0: Company, 1: string}> */
    private array $held = [];

    /** Failures since the last success; the held list may also keep leads whose counting failed. */
    private int $inRow = 0;

    private bool $tripped = false;

    /** Whether LIMIT in a row have a common cause, once asked (the answer holds for the run). */
    private ?bool $common = null;

    /**
     * @param  Closure(string): void  $onTrip  notes the common cause, given the last error
     * @param  (Closure(): bool)|null  $isCommon  asked once when LIMIT in a row are reached; null = always common
     * @param  bool  $rotateOnTrip  on a common cause, whether the held leads still go behind the others
     */
    public function __construct(
        private readonly LeadFailures $failures,
        private readonly string $step,
        private readonly Closure $onTrip,
        private readonly ?Closure $isCommon = null,
        private readonly bool $rotateOnTrip = true,
    ) {}

    /**
     * Site reads that failed at the network level (SiteUnreachable).
     *
     * @param  Closure(): bool  $canaryAnswers  whether a known-good site answers: then the server reaches the internet
     */
    public static function sites(LeadFailures $failures, PipelineHealth $health, Closure $canaryAnswers): self
    {
        return new self($failures, 'facts', static function (string $error) use ($health): void {
            Log::warning('outreach.pipeline.sites_unreachable', ['error' => $error]);
            self::note(fn () => $health->recordSitesUnreachable(
                'site reads failed '.self::LIMIT." times in a row at the network level and the canary site did not answer (last: {$error}) — check the server's internet access and DNS",
                Carbon::now(),
            ));
        }, isCommon: static fn (): bool => ! $canaryAnswers(), rotateOnTrip: false);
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

    /** @return int the leads parked (when LIMIT in a row turned out to be the leads' own and were counted) */
    public function failed(Company $company, string $error): int
    {
        $this->held[] = [$company, $error];
        if (++$this->inRow < self::LIMIT) {
            return 0;
        }
        if (! $this->common()) {
            return $this->settle(); // the leads' own (e.g. dead domains): counted, the step goes on
        }

        $this->tripped = true;
        ($this->onTrip)($error);
        $held = $this->release();
        if ($this->rotateOnTrip) {
            // A lead whose rotation fails is not held again: the end-of-step settle would count it after all.
            $this->each($held, fn (Company $lead, string $reason) => $this->failures->failed($lead, $this->step, $reason, counts: false), holdAgain: false);
        }

        return 0;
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
        $this->inRow = 0;

        return $this->each($this->release(), fn (Company $held, string $reason): bool => $this->failures->failed($held, $this->step, $reason));
    }

    /**
     * Writes each lead in its own try; the rest still get theirs when one fails. A lead whose write failed is held
     * again for the next settle when $holdAgain, else only reported.
     *
     * @param  array<int, array{0: Company, 1: string}>  $leads
     * @param  Closure(Company, string): mixed  $write  true when it parked the lead
     * @return int the leads parked
     */
    private function each(array $leads, Closure $write, bool $holdAgain = true): int
    {
        $parked = 0;
        foreach ($leads as $lead) {
            try {
                $parked += $write($lead[0], $lead[1]) === true ? 1 : 0;
            } catch (Throwable $e) {
                report($e);
                if ($holdAgain) {
                    $this->held[] = $lead;
                }
            }
        }

        return $parked;
    }

    private function common(): bool
    {
        return $this->common ??= $this->isCommon === null || ($this->isCommon)();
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
