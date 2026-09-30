<?php

declare(strict_types=1);

namespace App\Domains\Advisor\Outreach\Services\Tidy;

use App\Domains\Advisor\Outreach\Services\Pipeline\SiteUnreachable;
use App\Domains\Advisor\Outreach\Services\Pipeline\WebsiteReader;

/**
 * Looks for a company's email on its own website (brief 2026-09-30 §2): the home page and up to two contact pages
 * (WebsiteReader::contactPages, with its SSRF rules and 30 s budget), the addresses EmailExtractor accepts, and of
 * those only the ones whose domain takes mail (MailHost). Reads only; the caller records.
 */
final class ContactFinder
{
    public function __construct(
        private readonly WebsiteReader $reader,
        private readonly EmailExtractor $extractor,
        private readonly MailHost $mail,
    ) {}

    /** @throws SiteUnreachable a network failure: nothing is known about the site yet */
    public function find(string $domain): FinderResult
    {
        $pages = $this->reader->contactPages($domain);
        if ($pages === null) {
            return FinderResult::missing(FinderResult::NO_SITE);
        }

        $takesMail = [];
        $emails = array_filter(
            $this->extractor->fromPages($pages, $domain),
            function (SiteEmail $email) use (&$takesMail): bool {
                return $takesMail[$email->domain()] ??= $this->mail->receivesMail($email->domain());
            },
        );

        return $emails === [] ? FinderResult::missing(FinderResult::NO_EMAIL) : FinderResult::found($emails);
    }
}
