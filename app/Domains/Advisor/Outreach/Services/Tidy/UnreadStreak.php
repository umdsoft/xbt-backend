<?php

declare(strict_types=1);

namespace App\Domains\Advisor\Outreach\Services\Tidy;

use App\Domains\Advisor\Outreach\Models\Company;
use Closure;

/**
 * Sites the tidy could not look at (Unread: unreachable, blocked, no DNS) during one run, which may have a cause on
 * our side: our internet access or DNS, or a CDN refusing our address (owner decision 2026-09-30, fix round 1). Such
 * a lead is held, not written at once. A site that answers shows the held ones were the sites' own: they are written
 * then (a night, or no_site for a name that does not resolve). The guard:
 *  - LIMIT could-not-look results in a row: the canary is asked (once per streak). Silent → the cause is ours: the
 *    run stops and every held lead is left as it is. It answers → the network works: the held unreachable and
 *    no-DNS leads are written, and later ones of this streak are written at once;
 *  - blocked results are not explained by a working canary (a CDN may refuse us while the canary answers): they stay
 *    held, and BLOCKED_LIMIT more blocked results after the canary answered stop the run anyway, leaving them all;
 *  - at the end of the run, held unreachable or no-DNS leads that no answer or canary explained ask the canary first.
 * So one run never archives or counts a whole batch because the far side refuses us.
 */
final class UnreadStreak
{
    public const LIMIT = 10;

    public const BLOCKED_LIMIT = 10;

    /** @var array<int, array{0: Company, 1: Unread}> */
    private array $held = [];

    private int $inRow = 0;

    private int $blockedAfterCanary = 0;

    private bool $canaryAnswered = false;

    private ?string $stopped = null;

    /**
     * @param  Closure(Company, Unread): string  $write  writes one held lead (never throws), returns its outcome
     * @param  Closure(): bool  $canary  whether a known-good site answers with page text
     */
    public function __construct(
        private readonly Closure $write,
        private readonly Closure $canary,
    ) {}

    /** @return array<int, string> outcomes of the leads written (or left, when this stopped the run) now */
    public function failed(Company $company, Unread $unread): array
    {
        if ($this->canaryAnswered && $unread->networkLevel()) {
            return [($this->write)($company, $unread)]; // the network was shown to work in this streak
        }
        $this->held[] = [$company, $unread];
        $this->inRow++;
        if ($this->canaryAnswered) {
            return ++$this->blockedAfterCanary >= self::BLOCKED_LIMIT ? $this->stop(TidySummary::STOPPED_BLOCKED) : [];
        }
        if ($this->inRow < self::LIMIT) {
            return [];
        }
        if (! ($this->canary)()) {
            return $this->stop(TidySummary::STOPPED_NETWORK);
        }
        $this->canaryAnswered = true;

        return $this->writeHeld(static fn (Unread $u): bool => $u->networkLevel());
    }

    /**
     * A site answered (anything but a refusal of us): the held leads were the sites' own; a new streak begins.
     *
     * @return array<int, string>
     */
    public function answered(): array
    {
        $outcomes = $this->writeHeld(static fn (): bool => true);
        $this->inRow = 0;
        $this->blockedAfterCanary = 0;
        $this->canaryAnswered = false;

        return $outcomes;
    }

    /**
     * The run ends without a stop: held leads are written, after the canary when our network could be the cause.
     *
     * @return array<int, string>
     */
    public function finish(): array
    {
        $networkHeld = array_filter($this->held, static fn (array $h): bool => $h[1]->networkLevel()) !== [];
        if ($networkHeld && ! $this->canaryAnswered && ! ($this->canary)()) {
            return $this->stop(TidySummary::STOPPED_NETWORK);
        }

        return $this->answered();
    }

    /** @return string|null TidySummary::STOPPED_NETWORK | STOPPED_BLOCKED once the guard stopped the run */
    public function stopped(): ?string
    {
        return $this->stopped;
    }

    /** @return array<int, string> the held leads, left for another night without a record */
    private function stop(string $why): array
    {
        $this->stopped = $why;
        $left = array_map(
            static fn (array $h): string => $h[1]->kind === Unread::BLOCKED ? ContactsTidy::BLOCKED : ContactsTidy::UNREACHABLE,
            $this->held,
        );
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
