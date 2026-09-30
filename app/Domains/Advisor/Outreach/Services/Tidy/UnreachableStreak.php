<?php

declare(strict_types=1);

namespace App\Domains\Advisor\Outreach\Services\Tidy;

use App\Domains\Advisor\Outreach\Models\Company;
use Closure;

/**
 * Unreachable sites in a row during one ContactsTidy run, which may have one common cause: our own internet access
 * or DNS (like the pipeline's FailureStreak). An unreachable lead is held, not recorded at once. A site that
 * answers in between, or the end of the run, shows the held ones were the leads' own: they are recorded then. At
 * LIMIT in a row the canary decides (asked at most once per run): it answers → the leads' own, recorded, the run
 * goes on; it does not → the cause is ours: the run stops and the held leads are left as they are.
 */
final class UnreachableStreak
{
    public const LIMIT = 5;

    /** @var array<int, array{0: Company, 1: string}> */
    private array $held = [];

    private bool $tripped = false;

    private ?bool $canaryAnswers = null;

    /**
     * @param  Closure(Company, string): string  $record  records one unreachable lead (never throws), returns its outcome
     * @param  Closure(): bool  $canary  whether a known-good site answers
     */
    public function __construct(
        private readonly Closure $record,
        private readonly Closure $canary,
    ) {}

    /** @return array<int, string> outcomes of the leads this recorded (or left, on a trip) */
    public function failed(Company $company, string $error): array
    {
        $this->held[] = [$company, $error];
        if (count($this->held) < self::LIMIT) {
            return [];
        }
        if ($this->canaryAnswers ??= ($this->canary)()) {
            return $this->settle();
        }
        $this->tripped = true;
        $left = count($this->held);
        $this->held = [];

        return array_fill(0, $left, ContactsTidy::UNREACHABLE);
    }

    /**
     * The held leads were the leads' own: record them now.
     *
     * @return array<int, string> their outcomes
     */
    public function settle(): array
    {
        $held = $this->held;
        $this->held = [];

        return array_map(fn (array $lead): string => ($this->record)($lead[0], $lead[1]), $held);
    }

    public function tripped(): bool
    {
        return $this->tripped;
    }
}
