<?php

declare(strict_types=1);

namespace App\Domains\Advisor\Outreach\Services\Tidy;

/** What one ContactsTidy run did, for the command's one-line output and the log. */
final class TidySummary
{
    /** Sites in a row could not be read and the canary did not answer: the cause is ours. */
    public const STOPPED_NETWORK = 'network';

    /** Sites kept failing after the canary had answered (a CDN refusing us, DNS failing since): maybe ours. */
    public const STOPPED_UNREAD = 'unread';

    /** The run's wall-clock budget (outreach.tidy.minutes) ran out. */
    public const STOPPED_TIME = 'time';

    /** Reasons a lead is archived with, in the order they are reported. */
    public const ARCHIVE_REASONS = [
        ContactsTidy::NO_EMAIL, ContactsTidy::NO_SITE, ContactsTidy::SITE_MOVED,
        ContactsTidy::SITE_UNREACHABLE, ContactsTidy::SITE_BLOCKED, ContactsTidy::NO_DNS,
    ];

    /**
     * @param  int  $emails  site addresses recorded as contacts
     * @param  array<string, int>  $archived  leads moved to closed_no_contact, by reason (ARCHIVE_REASONS)
     * @param  int  $unreachable  sites unreachable (or on a non-public address) tonight, left for another night
     * @param  int  $blocked  sites that refused us tonight, left for another night
     * @param  int  $noDns  names that did not resolve tonight, left for another night
     * @param  int  $skipped  leads left alone: changed during the run, or the address could not be recorded
     * @param  int  $failed  leads with an unexpected error (reported)
     * @param  string|null  $stopped  STOPPED_NETWORK | STOPPED_UNREAD | STOPPED_TIME | null (every selected lead was taken)
     */
    public function __construct(
        public readonly int $emails,
        public readonly array $archived,
        public readonly int $unreachable,
        public readonly int $blocked,
        public readonly int $noDns,
        public readonly int $skipped,
        public readonly int $failed,
        public readonly ?string $stopped,
    ) {}

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'emails' => $this->emails, 'archived' => $this->archived, 'unreachable' => $this->unreachable,
            'blocked' => $this->blocked, 'no_dns' => $this->noDns, 'skipped' => $this->skipped,
            'failed' => $this->failed, 'stopped' => $this->stopped,
        ];
    }

    public function line(): string
    {
        $reasons = implode(', ', array_map(
            fn (string $reason): string => $reason.' '.($this->archived[$reason] ?? 0),
            self::ARCHIVE_REASONS,
        ));

        return "emails found {$this->emails}; archived ".array_sum($this->archived)." ({$reasons}); "
            ."unreachable {$this->unreachable}; blocked {$this->blocked}; no dns {$this->noDns}; "
            ."skipped {$this->skipped}; failed {$this->failed}; stopped: ".($this->stopped ?? 'no');
    }
}
