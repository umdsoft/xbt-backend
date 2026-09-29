<?php

declare(strict_types=1);

namespace App\Domains\Advisor\Outreach\Services\Pipeline;

use App\Domains\Advisor\Outreach\Services\Letters\HookRules;

/**
 * The company's own name for the letter (facts.brand_name). The AI-node only proposes it. It is kept when it is
 * shaped like a name, has no banned words or contact details, is shown in the website text, and is anchored to
 * THIS lead: it equals the CRM name, starts with the CRM name's first word, or shares a prefix with the domain.
 * So a partner ("Microsoft"), a slogan, a page heading or a parked page's registrar never names the letter.
 * Mirrored by ai-node outreach/eval.py brand_name(); keep both in step.
 */
final class BrandName
{
    /** Length bounds (characters) and word limit of a brand name. */
    private const MIN = 2;

    private const MAX = 80;

    private const WORDS = 5;

    /** Letters, combining marks, digits, spaces and . & ' + - only. */
    private const SHAPE = "/^[\\p{L}\\p{M}\\p{Nd} .&'+-]+$/u";

    /** The brand and the domain's first label must share this many leading characters (fewer when one is shorter). */
    private const ANCHOR_PREFIX = 4;

    /** The brand as the site spells it, or '' when it is not acceptable for this lead. */
    public static function fromSite(string $brand, string $siteText, string $crmName, string $domain): string
    {
        $brand = self::squash($brand);
        if (! self::wellFormed($brand)) {
            return '';
        }
        $spelling = self::siteSpelling($brand, self::squash($siteText));

        return $spelling !== null && self::anchored($spelling, $crmName, $domain) ? $spelling : '';
    }

    /** A stored brand names the letter only while it passes the shape and anchor rules (facts stored before them). */
    public static function usable(string $brand, string $crmName, string $domain): bool
    {
        $brand = self::squash($brand);

        return self::wellFormed($brand) && self::anchored($brand, $crmName, $domain);
    }

    private static function wellFormed(string $brand): bool
    {
        $length = mb_strlen($brand);

        return $length >= self::MIN && $length <= self::MAX
            && count(explode(' ', $brand)) <= self::WORDS
            && preg_match(self::SHAPE, $brand) === 1
            && ! HookRules::hasContactDetails($brand)
            && ! HookRules::hasBannedWords($brand);
    }

    /** The exact string when the site has it, else the site's own characters at the case-insensitive match. */
    private static function siteSpelling(string $brand, string $site): ?string
    {
        if (str_contains($site, $brand)) {
            return $brand;
        }
        $at = mb_strpos(HookRules::simpleLower($site), HookRules::simpleLower($brand));

        return $at === false ? null : mb_substr($site, $at, mb_strlen($brand));
    }

    private static function anchored(string $brand, string $crmName, string $domain): bool
    {
        $brand = HookRules::simpleLower($brand);
        $crm = HookRules::simpleLower(self::squash($crmName));
        if ($crm !== '' && (str_replace(' ', '', $brand) === str_replace(' ', '', $crm)
            || explode(' ', $brand)[0] === explode(' ', $crm)[0])) {
            return true;
        }

        return self::sharesPrefix(self::lettersAndDigits($brand), self::lettersAndDigits(self::domainLabel($domain)));
    }

    private static function sharesPrefix(string $a, string $b): bool
    {
        $need = min(self::ANCHOR_PREFIX, mb_strlen($a), mb_strlen($b));

        return $need > 0 && mb_substr($a, 0, $need) === mb_substr($b, 0, $need);
    }

    /** "exadel" from exadel.com (domains are stored lowercase, without scheme, www or path). */
    private static function domainLabel(string $domain): string
    {
        $host = preg_replace('/^www\./', '', HookRules::simpleLower(trim($domain))) ?? '';

        return explode('.', $host)[0];
    }

    private static function lettersAndDigits(string $s): string
    {
        return preg_replace('/[^\p{L}\p{Nd}]+/u', '', $s) ?? '';
    }

    private static function squash(string $s): string
    {
        return trim(preg_replace('/\s+/u', ' ', $s) ?? '');
    }
}
