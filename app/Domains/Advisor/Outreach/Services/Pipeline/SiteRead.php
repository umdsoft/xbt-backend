<?php

declare(strict_types=1);

namespace App\Domains\Advisor\Outreach\Services\Pipeline;

/**
 * The outcome of WebsiteReader::contactPages(): the pages read (home first) when the status is readable, else why
 * not, with the HTTP status or the host the site moved to where one applies. Also WebsiteReader's internal refusal
 * of a single request (no pages).
 */
final class SiteRead
{
    /** @param  array<int, array{url: string, html: string}>  $pages */
    private function __construct(
        public readonly PageStatus $status,
        public readonly array $pages,
        public readonly ?int $httpStatus,
        public readonly ?string $movedTo,
    ) {}

    /** @param  non-empty-array<int, array{url: string, html: string}>  $pages  home page first */
    public static function pages(PageStatus $status, array $pages): self
    {
        return new self($status, array_values($pages), null, null);
    }

    public static function refused(PageStatus $status, ?int $httpStatus = null, ?string $movedTo = null): self
    {
        return new self($status, [], $httpStatus, $movedTo);
    }

    public function readable(): bool
    {
        return $this->pages !== [];
    }

    /**
     * Whether the site's server answered us over HTTP (a page, an error status, a redirect): our network and DNS
     * worked for it. Not for a name that does not resolve, a non-public address or a refusal that made no request.
     */
    public function answered(): bool
    {
        return $this->readable() || $this->httpStatus !== null
            || in_array($this->status, [PageStatus::NotHtml, PageStatus::MovedOffSite, PageStatus::TooLarge], true);
    }

    /** @return array<string, int|string> the status and, where they apply, http_status and target_host, for an audit */
    public function details(): array
    {
        return array_filter(
            ['status' => $this->status->value, 'http_status' => $this->httpStatus, 'target_host' => $this->movedTo],
            static fn ($v): bool => $v !== null,
        );
    }
}
