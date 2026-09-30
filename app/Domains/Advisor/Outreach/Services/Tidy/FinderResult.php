<?php

declare(strict_types=1);

namespace App\Domains\Advisor\Outreach\Services\Tidy;

use App\Domains\Advisor\Outreach\Services\Pipeline\SiteRead;

/** What ContactFinder found: how the site was read (WebsiteReader::contactPages) and the addresses to write to. */
final class FinderResult
{
    /** @param  array<int, SiteEmail>  $emails  best first; empty when the site was not readable */
    public function __construct(
        public readonly SiteRead $site,
        public readonly array $emails,
    ) {}
}
