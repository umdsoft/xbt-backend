<?php

declare(strict_types=1);

namespace App\Domains\Advisor\Outreach\Services\Tidy;

use App\Domains\Advisor\Outreach\Services\Pipeline\SiteRead;

/** What ContactFinder found: how the site was read (WebsiteReader::contactPages) and the addresses to write to. */
final class FinderResult
{
    /** No usable website: 404/410, not HTML, a thin page, a domain that does not resolve, a rules refusal. */
    public const NO_SITE = 'no_site';

    /** The site was read, but it shows no address the CRM may record (or its domain takes no mail). */
    public const NO_EMAIL = 'no_email_on_site';

    /** @param  array<int, SiteEmail>  $emails  best first; empty when the site was not readable */
    public function __construct(
        public readonly SiteRead $site,
        public readonly array $emails,
    ) {}
}
