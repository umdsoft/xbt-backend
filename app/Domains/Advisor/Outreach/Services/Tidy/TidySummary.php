<?php

declare(strict_types=1);

namespace App\Domains\Advisor\Outreach\Services\Tidy;

/** What one ContactsTidy run did, for the command's one-line output and the log. */
final class TidySummary
{
    /** 5 sites in a row were unreachable and the canary did not answer: the cause is ours. */
    public const STOPPED_NETWORK = 'network';

    /** The run's wall-clock budget (outreach.tidy.minutes) ran out. */
    public const STOPPED_TIME = 'time';

    /** Reasons a lead is archived with, in the order they are reported. */
    public const ARCHIVE_REASONS = [FinderResult::NO_EMAIL, FinderResult::NO_SITE, ContactsTidy::SITE_UNREACHABLE];

    /**
     * @param  int  $emails  site addresses recorded as contacts
     * @param  array<string, int>  $archived  leads moved to closed_no_contact, by reason (ARCHIVE_REASONS)
     * @param  int  $unreachable  sites unreachable tonight, left for another night
     * @param  int  $skipped  leads left alone: changed during the run, or the address could not be recorded
     * @param  int  $failed  leads with an unexpected error (reported)
     * @param  string|null  $stopped  STOPPED_NETWORK | STOPPED_TIME | null (every selected lead was taken)
     */
    public function __construct(
        public readonly int $emails,
        public readonly array $archived,
        public readonly int $unreachable,
        public readonly int $skipped,
        public readonly int $failed,
        public readonly ?string $stopped,
    ) {}

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'emails' => $this->emails, 'archived' => $this->archived, 'unreachable' => $this->unreachable,
            'skipped' => $this->skipped, 'failed' => $this->failed, 'stopped' => $this->stopped,
        ];
    }

    public function line(): string
    {
        $reasons = implode(', ', array_map(
            fn (string $reason): string => $reason.' '.($this->archived[$reason] ?? 0),
            self::ARCHIVE_REASONS,
        ));

        return "emails found {$this->emails}; archived ".array_sum($this->archived)." ({$reasons}); "
            ."unreachable {$this->unreachable}; skipped {$this->skipped}; failed {$this->failed}; "
            .'stopped: '.($this->stopped ?? 'no');
    }
}
