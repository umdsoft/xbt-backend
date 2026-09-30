<?php

declare(strict_types=1);

namespace App\Domains\Advisor\Outreach\Services\Tidy;

/**
 * An address a company publishes on its own website (EmailExtractor), with the page it was found on. It names a
 * mailbox, never a person: the contact is recorded as "<Mailbox> team", which the letter templates greet as the
 * company's team (LetterTemplates::NOT_A_PERSON has "team").
 */
final class SiteEmail
{
    /** @param  string  $roleType  bd (sales, business, partner mailboxes) or other */
    public function __construct(
        public readonly string $email,
        public readonly string $pageUrl,
        public readonly string $roleType,
    ) {}

    public function localPart(): string
    {
        return (string) strstr($this->email, '@', before_needle: true);
    }

    public function domain(): string
    {
        return substr((string) strrchr($this->email, '@'), 1);
    }

    /** "sales@acme.com" → "Sales team". */
    public function teamName(): string
    {
        return ucfirst($this->localPart()).' team';
    }
}
