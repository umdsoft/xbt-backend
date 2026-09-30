<?php

declare(strict_types=1);

namespace App\Domains\Advisor\Outreach\Services\Tidy;

/**
 * A site the tidy could not look at tonight: nothing is decided about it until the cause is shown to be the site's
 * own (UnreadStreak). "Could not look" is never "nothing found".
 */
final class Unread
{
    /** A network failure: connect, timeout, HTTP 5xx (SiteUnreachable). */
    public const UNREACHABLE = 'unreachable';

    /** The site refused us: HTTP 401, 403, 429 or 451. */
    public const BLOCKED = 'blocked';

    /** Neither the domain nor its www host resolves: no site, once our own DNS is shown to work. */
    public const NO_DNS = 'no_dns';

    /**
     * @param  string  $kind  UNREACHABLE | BLOCKED | NO_DNS
     * @param  array<string, int|string>  $details  for the audit: status, http_status, error
     */
    public function __construct(
        public readonly string $kind,
        public readonly array $details,
    ) {}

    /** Whether our own network or DNS could be the cause (the canary tells). */
    public function networkLevel(): bool
    {
        return $this->kind !== self::BLOCKED;
    }
}
