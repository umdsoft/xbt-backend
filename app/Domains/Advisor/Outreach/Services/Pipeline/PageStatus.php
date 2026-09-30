<?php

declare(strict_types=1);

namespace App\Domains\Advisor\Outreach\Services\Pipeline;

/**
 * Why WebsiteReader::contactPages() could or could not read a company's site. A network failure (connect, timeout,
 * HTTP 5xx) is not a status: it is SiteUnreachable, as for read().
 */
enum PageStatus: string
{
    /** The home page was read. */
    case Ok = 'ok';

    /** The home page is larger than MAX_BYTES: its first MAX_BYTES were read. */
    case TooLarge = 'too_large';

    /** The home page was read but has less text than MIN_TEXT (a script shell, a parked page). */
    case Thin = 'thin';

    /** The site refused us: HTTP 401, 403, 429 or 451 (bot protection, rate limit, legal block). */
    case Blocked = 'blocked';

    /** HTTP 404 or 410 on the home page. */
    case NotFound = 'not_found';

    /** The home page is not HTML. */
    case NotHtml = 'not_html';

    /** The home page redirects to another domain (SiteRead::$movedTo). */
    case MovedOffSite = 'moved_off_site';

    /** Neither the domain nor its www host resolves. */
    case NoDns = 'no_dns';

    /** The host resolves only to non-public addresses (a parked domain, or our resolver misbehaving): never requested. */
    case NonPublic = 'non_public';

    /** The read rules refused it (another port, too many redirects, another 4xx, an invalid domain, a malformed URL). */
    case Refused = 'refused';

    /** Whether pages came back to search. */
    public function readable(): bool
    {
        return in_array($this, [self::Ok, self::TooLarge, self::Thin], true);
    }

    /** The status of a non-2xx, non-redirect, non-5xx answer. */
    public static function forHttp(int $status): self
    {
        return match (true) {
            in_array($status, [401, 403, 429, 451], true) => self::Blocked,
            in_array($status, [404, 410], true) => self::NotFound,
            default => self::Refused,
        };
    }
}
