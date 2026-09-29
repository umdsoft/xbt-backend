<?php

declare(strict_types=1);

namespace App\Domains\Advisor\Outreach\Services\Pipeline;

use App\Domains\Advisor\Outreach\Services\Letters\HookRules;

/**
 * The company's own name for the letter (facts.brand_name). The AI-node only proposes it. It is kept when it is
 * shaped like a name, has no banned words or contact details, is shown in the website text, and is anchored to
 * THIS lead. Both sides are compared lowercased with only letters (any script) and digits kept:
 * - domain: the brand and the domain's first label are prefixes of one another ("Forte Group" / fortegroup.com);
 * - CRM: the whole CRM name, legal forms dropped, contains the brand or the brand contains it;
 * and in both cases the shorter side has at least MIN_ANCHOR characters. So a partner ("Microsoft"), a slogan, a
 * generic heading ("Software Development Services" on softserve.com) or a short word ("IT" on itransition.com)
 * never names the letter. Mirrored by ai-node outreach/eval.py brand_name(); keep both in step.
 */
final class BrandName
{
    /** Length bounds (characters) and word limit of a brand name. */
    private const MIN = 2;

    private const MAX = 80;

    private const WORDS = 5;

    /** Letters, combining marks, digits, spaces and . & ' + - only. */
    private const SHAPE = "/^[\\p{L}\\p{M}\\p{Nd} .&'+-]+$/u";

    /** Characters the shorter side of an anchor needs (brand vs domain label, brand vs CRM name). */
    private const MIN_ANCHOR = 4;

    /**
     * Legal forms dropped from the (lowercased) CRM name before the comparison, as whole words with an optional
     * final dot: LLC, Ltd, Limited, GmbH, Inc, Corp, LLP, Pvt, JSC, OOO/ООО, ОАО, ЗАО, ПАО, АО, ТОО, A.Ş./AŞ,
     * Sp. z o.o.
     */
    private const LEGAL_FORMS = '~(?<![\p{L}\p{N}])(?:l\.?l\.?c|ltd|limited|gmbh|inc|corp|llp|pvt|jsc|ooo|ооо|оао|зао|пао|ао|тоо|a\.?ş|sp\.?\s*z\s*o\.?\s*o)\.?(?![\p{L}\p{N}])~u';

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
        $brand = self::normalised($brand);
        $crm = self::normalised(preg_replace(self::LEGAL_FORMS, ' ', HookRules::simpleLower($crmName)) ?? '');

        return self::overlaps($brand, $crm, anywhere: true)
            || self::overlaps($brand, self::normalised(self::domainLabel($domain)), anywhere: false);
    }

    /** The shorter string has at least MIN_ANCHOR characters and starts (or, $anywhere, is contained in) the longer. */
    private static function overlaps(string $a, string $b, bool $anywhere): bool
    {
        [$short, $long] = mb_strlen($a) <= mb_strlen($b) ? [$a, $b] : [$b, $a];
        if (mb_strlen($short) < self::MIN_ANCHOR) {
            return false;
        }

        return $anywhere ? str_contains($long, $short) : str_starts_with($long, $short);
    }

    /** "exadel" from exadel.com (domains are stored lowercase, without scheme, www or path). */
    private static function domainLabel(string $domain): string
    {
        $host = preg_replace('/^www\./', '', HookRules::simpleLower(trim($domain))) ?? '';

        return explode('.', $host)[0];
    }

    /** Lowercase (one-to-one, like the node), letters of any script and decimal digits only. */
    private static function normalised(string $s): string
    {
        return preg_replace('/[^\p{L}\p{Nd}]+/u', '', HookRules::simpleLower($s)) ?? '';
    }

    private static function squash(string $s): string
    {
        return trim(preg_replace('/\s+/u', ' ', $s) ?? '');
    }
}
