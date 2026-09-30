<?php

declare(strict_types=1);

namespace App\Domains\Advisor\Outreach\Services\Tidy;

/**
 * A site the tidy could not look at tonight: nothing is decided about it until the cause is shown to be the site's
 * own (UnreadStreak), and then it only counts a night. "Could not look" is never "nothing found".
 */
final class Unread
{
    /** A network failure: connect, timeout, HTTP 5xx (SiteUnreachable). */
    public const UNREACHABLE = 'unreachable';

    /** The site refused us: HTTP 401, 403, 429 or 451. */
    public const BLOCKED = 'blocked';

    /** Neither the domain nor its www host resolves (a missing name and a failed lookup look the same). */
    public const NO_DNS = 'no_dns';

    /** The host resolves only to non-public addresses (a parked domain, or our resolver misbehaving). */
    public const NON_PUBLIC = 'non_public';

    /**
     * @param  string  $kind  UNREACHABLE | BLOCKED | NO_DNS | NON_PUBLIC
     * @param  array<string, int|string>  $details  for the audit: status, http_status, error
     */
    public function __construct(
        public readonly string $kind,
        public readonly array $details,
    ) {}

    /**
     * Whether a canary answering after this result shows the cause was the site's: our network works (unreachable)
     * and our resolver gives public addresses (non-public). Not for a blocked site (a CDN may refuse us while the
     * canary answers), nor for a name that does not resolve (owner decision: never on the canary alone).
     */
    public function canaryExplains(): bool
    {
        return $this->kind === self::UNREACHABLE || $this->kind === self::NON_PUBLIC;
    }

    /** The outcome counted while the lead waits for another night. */
    public function waiting(): string
    {
        return match ($this->kind) {
            self::BLOCKED => ContactsTidy::BLOCKED,
            self::NO_DNS => ContactsTidy::NO_DNS_WAITING,
            default => ContactsTidy::UNREACHABLE,
        };
    }
}
