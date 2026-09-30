<?php

declare(strict_types=1);

namespace App\Domains\Advisor\Outreach\Services\Tidy;

/**
 * Addresses a company publishes on its own website that the CRM may write to (brief 2026-09-30 §2). The HTML is
 * untrusted data: only strings of a strict address shape are taken, from mailto links, Cloudflare-protected
 * links and the entity-decoded page, and kept only when
 *  - the address is on the company's domain or one of its subdomains (no gmail.com, no partner's domain),
 *  - it is no longer than MAX_LENGTH and not an image name such as "logo@2x.png",
 *  - its mailbox is not one nobody decides in (BLOCKED: noreply, careers, support, ...).
 * The rest is ranked: sales and partnership mailboxes first, then info/contact/office..., then any other.
 */
final class EmailExtractor
{
    public const MAX_LENGTH = 254;

    /** A local part of up to 64 characters and a hostname; matched case-insensitively. */
    private const ADDRESS = '[a-z0-9](?:[a-z0-9._%+\-]{0,62}[a-z0-9])?@(?:[a-z0-9](?:[a-z0-9\-]{0,61}[a-z0-9])?\.)+[a-z]{2,63}';

    /** An address inside text: not glued to more address characters on either side. */
    private const IN_TEXT = '/(?<![a-z0-9._%+\-])('.self::ADDRESS.')(?![a-z0-9\-]|\.[a-z0-9])/i';

    /** Cloudflare's email protection: a hex key byte, then the address XOR-ed with it. */
    private const CLOUDFLARE = '~(?:data-cfemail\s*=\s*["\']|/cdn-cgi/l/email-protection#)([0-9a-f]{4,512})~i';

    private const IMAGE = '/\.(png|jpe?g|gif|svg|webp|avif|bmp|ico|tiff?)$/';

    /** Mailboxes nobody decides in: the whole local part, or its start (see startsWith). */
    private const BLOCKED = [
        'noreply', 'no-reply', 'donotreply', 'do-not-reply', 'privacy', 'gdpr', 'dpo', 'dataprotection', 'abuse',
        'postmaster', 'webmaster', 'hostmaster', 'careers', 'career', 'jobs', 'job', 'hr', 'cv', 'recruit', 'talent',
        'vacancy', 'vacancies', 'press', 'media', 'pr', 'invoice', 'invoices', 'billing', 'accounts', 'accounting',
        'legal', 'compliance', 'security', 'support', 'help', 'helpdesk', 'servicedesk',
    ];

    /** Words up to this long start a longer local part only before a non-letter: "pr" drops "pr.team", not "projects". */
    private const SHORT_WORD = 3;

    /** Best mailboxes first; any other address comes after them, in page order. */
    private const RANKED = [
        'sales', 'business', 'bd', 'partner', 'partners', 'partnership', 'partnerships', 'info', 'contact', 'contacts',
        'hello', 'office', 'enquiries', 'inquiries', 'general', 'mail',
    ];

    /** Ranked mailboxes recorded with role_type bd. */
    private const BUSINESS_DEVELOPMENT = ['sales', 'business', 'bd', 'partner', 'partners', 'partnership', 'partnerships'];

    /**
     * @param  array<int, array{url: string, html: string}>  $pages  home page first (WebsiteReader::contactPages)
     * @param  string  $domain  the company's domain
     * @return array<int, SiteEmail> best first; each address once, with the first page it was seen on
     */
    public function fromPages(array $pages, string $domain): array
    {
        $domain = strtolower($domain);
        $found = [];
        foreach ($pages as $page) {
            foreach (self::addresses($page['html']) as $email) {
                if (isset($found[$email]) || ! self::usable($email, $domain)) {
                    continue;
                }
                $word = self::rankedWord((string) strstr($email, '@', before_needle: true));
                $found[$email] = [
                    new SiteEmail($email, $page['url'], in_array($word, self::BUSINESS_DEVELOPMENT, true) ? 'bd' : 'other'),
                    $word === null ? count(self::RANKED) : (int) array_search($word, self::RANKED, true),
                    count($found),
                ];
            }
        }
        usort($found, static fn (array $a, array $b): int => [$a[1], $a[2]] <=> [$b[1], $b[2]]);

        return array_column($found, 0);
    }

    /** @return array<int, string> lowercased addresses in the order found: mailto links, protected links, the text */
    private static function addresses(string $html): array
    {
        $out = [];
        preg_match_all('~href\s*=\s*["\']\s*mailto:([^"\']*)["\']~i', $html, $mailto);
        foreach ($mailto[1] ?? [] as $value) {
            // "mailto:a@x.com,b@x.com?subject=Hi" — entities first (&amp;), then the query goes, then %-decoding.
            $value = rawurldecode(explode('?', html_entity_decode($value, ENT_QUOTES | ENT_HTML5, 'UTF-8'), 2)[0]);
            array_push($out, ...array_map('trim', preg_split('/[,;]/', $value) ?: []));
        }
        preg_match_all(self::CLOUDFLARE, $html, $protected);
        array_push($out, ...array_map(self::cloudflare(...), $protected[1] ?? []));
        $out = array_filter($out, static fn (string $a): bool => preg_match('/^'.self::ADDRESS.'$/iD', $a) === 1);

        preg_match_all(self::IN_TEXT, html_entity_decode($html, ENT_QUOTES | ENT_HTML5, 'UTF-8'), $text);

        return array_map('strtolower', [...$out, ...($text[1] ?? [])]);
    }

    private static function cloudflare(string $hex): string
    {
        if (strlen($hex) % 2 !== 0) {
            return '';
        }
        $key = (int) hexdec(substr($hex, 0, 2));
        $out = '';
        for ($i = 2; $i < strlen($hex); $i += 2) {
            $out .= chr((int) hexdec(substr($hex, $i, 2)) ^ $key);
        }

        return $out;
    }

    private static function usable(string $email, string $domain): bool
    {
        [$local, $host] = explode('@', $email, 2);

        return strlen($email) <= self::MAX_LENGTH
            && ! str_contains($local, '..')
            && ($host === $domain || str_ends_with($host, '.'.$domain))
            && preg_match(self::IMAGE, $email) !== 1
            && ! self::blocked($local);
    }

    private static function blocked(string $local): bool
    {
        foreach (self::BLOCKED as $word) {
            if (self::startsWith($local, $word, plainPrefix: true)) {
                return true;
            }
        }

        return false;
    }

    private static function rankedWord(string $local): ?string
    {
        foreach (self::RANKED as $word) {
            if (self::startsWith($local, $word, plainPrefix: false)) {
                return $word;
            }
        }

        return null;
    }

    /**
     * $local is $word, or starts with it before a non-letter ("sales.eu", "hr-team", "careers2026"); with
     * $plainPrefix, a word longer than SHORT_WORD also as any prefix ("recruitment", "supportdesk").
     */
    private static function startsWith(string $local, string $word, bool $plainPrefix): bool
    {
        if (! str_starts_with($local, $word)) {
            return false;
        }
        $rest = substr($local, strlen($word));

        return $rest === '' || ! ctype_alpha($rest[0]) || ($plainPrefix && strlen($word) > self::SHORT_WORD);
    }
}
