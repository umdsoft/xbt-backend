<?php

declare(strict_types=1);

namespace App\Domains\Advisor\Outreach\Services\Tidy;

use App\Domains\Advisor\Outreach\Models\Company;
use Closure;

/**
 * Sites the tidy could not look at (Unread: unreachable, blocked, no DNS, non-public address) during one run, which
 * may have a cause on our side: our internet access or DNS, or a CDN refusing our address (owner decisions
 * 2026-09-30, fix rounds 1 and 2). Such a lead is held, never written at once, and written (one could-not-look night;
 * the third archives) only on evidence that came after it:
 *  - a company site that answered us over HTTP later in the run writes every held lead;
 *  - LIMIT could-not-look results in a row ask the canary (once per streak). Silent: the cause is ours, the run
 *    stops, every held lead is left. It answers: the held unreachable and non-public leads are written; blocked and
 *    no-DNS ones stay held (a working canary does not explain them), and from then on EVERY could-not-look result is
 *    held and counts toward STOP_AFTER_CANARY more in a row, which stop the run and leave them all;
 *  - at the end of the run, held unreachable or non-public leads ask a fresh canary first (silent: stop, leave all);
 *    held blocked leads are written (their server answered us, if only with a refusal); held no-DNS leads are left
 *    without a night, since a no-DNS night is never written on the canary alone.
 * So an outage or a block on our side, even one starting after a positive canary, leaves at most a streak unwritten;
 * it never archives or counts a batch. Blocked leads between readable sites do get nights: a CDN refusing us for
 * three nights running would archive those of its customers that sit between readable sites (by design).
 */
final class UnreadStreak
{
    public const LIMIT = 10;

    public const STOP_AFTER_CANARY = 10;

    /** @var array<int, array{0: Company, 1: Unread}> */
    private array $held = [];

    private int $inRow = 0;

    private int $afterCanary = 0;

    private bool $canaryAnswered = false;

    private ?string $stopped = null;

    /**
     * @param  Closure(Company, Unread): string  $write  writes one held lead's night (never throws), returns its outcome
     * @param  Closure(): bool  $canary  whether a known-good site answers with page text, asked fresh on each call
     */
    public function __construct(
        private readonly Closure $write,
        private readonly Closure $canary,
    ) {}

    /** @return array<int, string> outcomes of the leads written (or left, when this stopped the run) now */
    public function failed(Company $company, Unread $unread): array
    {
        $this->held[] = [$company, $unread];
        if ($this->canaryAnswered) {
            return ++$this->afterCanary >= self::STOP_AFTER_CANARY ? $this->stop(TidySummary::STOPPED_UNREAD) : [];
        }
        if (++$this->inRow < self::LIMIT) {
            return [];
        }
        if (! ($this->canary)()) {
            return $this->stop(TidySummary::STOPPED_NETWORK);
        }
        $this->canaryAnswered = true;

        return $this->writeHeld(static fn (Unread $u): bool => $u->canaryExplains());
    }

    /**
     * A company site answered us over HTTP: every held lead came before that answer and was the site's own; a new
     * streak begins.
     *
     * @return array<int, string>
     */
    public function answered(): array
    {
        $outcomes = $this->writeHeld(static fn (): bool => true);
        $this->inRow = 0;
        $this->afterCanary = 0;
        $this->canaryAnswered = false;

        return $outcomes;
    }

    /**
     * The run ends without a stop.
     *
     * @return array<int, string>
     */
    public function finish(): array
    {
        $explained = array_filter($this->held, static fn (array $h): bool => $h[1]->canaryExplains()) !== [];
        if ($explained && ! ($this->canary)()) {
            return $this->stop(TidySummary::STOPPED_NETWORK);
        }
        $outcomes = $this->writeHeld(static fn (Unread $u): bool => $u->kind !== Unread::NO_DNS);

        return [...$outcomes, ...$this->leave()];
    }

    /** @return string|null TidySummary::STOPPED_NETWORK | STOPPED_UNREAD once the guard stopped the run */
    public function stopped(): ?string
    {
        return $this->stopped;
    }

    /** @return array<int, string> the held leads, left for another night without a record */
    private function stop(string $why): array
    {
        $this->stopped = $why;

        return $this->leave();
    }

    /** @return array<int, string> */
    private function leave(): array
    {
        $left = array_map(static fn (array $h): string => $h[1]->waiting(), $this->held);
        $this->held = [];

        return $left;
    }

    /**
     * @param  Closure(Unread): bool  $which
     * @return array<int, string>
     */
    private function writeHeld(Closure $which): array
    {
        $outcomes = [];
        $kept = [];
        foreach ($this->held as $lead) {
            if ($which($lead[1])) {
                $outcomes[] = ($this->write)($lead[0], $lead[1]);
            } else {
                $kept[] = $lead;
            }
        }
        $this->held = $kept;

        return $outcomes;
    }
}
