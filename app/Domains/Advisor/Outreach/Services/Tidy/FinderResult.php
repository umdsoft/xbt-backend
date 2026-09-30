<?php

declare(strict_types=1);

namespace App\Domains\Advisor\Outreach\Services\Tidy;

/** What ContactFinder found on a company's site: addresses to write to (best first), or why there are none. */
final class FinderResult
{
    /** No usable website: 4xx, not HTML, refused by the read rules, or an invalid domain. */
    public const NO_SITE = 'no_site';

    /** The site was read, but it shows no address the CRM may record (or its domain takes no mail). */
    public const NO_EMAIL = 'no_email_on_site';

    /** @param  array<int, SiteEmail>  $emails */
    private function __construct(
        public readonly array $emails,
        public readonly ?string $missing,
    ) {}

    /** @param  non-empty-array<int, SiteEmail>  $emails  best first */
    public static function found(array $emails): self
    {
        return new self(array_values($emails), null);
    }

    /** @param  string  $reason  NO_SITE | NO_EMAIL */
    public static function missing(string $reason): self
    {
        return new self([], $reason);
    }
}
