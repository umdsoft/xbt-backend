<?php

declare(strict_types=1);

namespace App\Domains\Advisor\Outreach\Services\Pipeline;

use App\Domains\Advisor\Outreach\Services\Letters\HookRules;

/**
 * The company's own name for the letter (facts.brand_name). The AI-node only proposes it. It is kept when it is
 * shaped like a name, has no banned words or contact details, is shown in the website text, is anchored to THIS
 * lead and is not made of generic words only:
 * - domain anchor: the brand and the domain's first label, lowercased with letters and digits only, are prefixes of
 *   one another and the shorter has at least MIN_ANCHOR characters ("Forte Group" / fortegroup.com);
 * - CRM anchor: the brand's words and the CRM name's words (legal forms dropped from both) start the same way,
 *   word by word, and the brand has at least MIN_ANCHOR letters and digits ("Forte" / Forte Group, not "Group");
 * - generic: a brand whose every word is in GENERIC ("Software", "Cloud Solutions") is dropped whichever anchor holds.
 * So a partner ("Microsoft"), a slogan, a navigation item or a short word ("IT" on itransition.com) never names
 * the letter. Mirrored by ai-node outreach/eval.py brand_name(); keep both in step.
 */
final class BrandName
{
    /** Length bounds (characters) and word limit of a brand name. */
    private const MIN = 2;

    private const MAX = 80;

    private const WORDS = 5;

    /** Letters, combining marks, digits, spaces and . & ' + - only. */
    private const SHAPE = "/^[\\p{L}\\p{M}\\p{Nd} .&'+-]+$/u";

    /** Letters and digits an anchor needs: the shorter of brand and domain label, the brand for the CRM anchor. */
    private const MIN_ANCHOR = 4;

    /**
     * Legal forms dropped from the (lowercased) brand and CRM name before the CRM comparison, as whole words with an
     * optional final dot: LLC, Ltd, Limited, GmbH, Inc, Corp, LLP, Pvt, JSC, OOO/ООО, ОАО, ЗАО, ПАО, АО, ТОО,
     * A.Ş./AŞ, Sp. z o.o. Also used by the sanctions screening (Sanctions\SanctionsNames).
     */
    public const LEGAL_FORMS = '~(?<![\p{L}\p{N}])(?:l\.?l\.?c|ltd|limited|gmbh|inc|corp|llp|pvt|jsc|ooo|ооо|оао|зао|пао|ао|тоо|a\.?ş|sp\.?\s*z\s*o\.?\s*o)\.?(?![\p{L}\p{N}])~u';

    /**
     * Words that name no company on their own: a brand made only of them is a heading or a navigation item. The
     * sanctions screening treats them as not distinctive (Sanctions\SanctionsNames).
     */
    public const GENERIC = [
        'solutions', 'solution', 'systems', 'system', 'technologies', 'technology', 'tech', 'group', 'software', 'soft',
        'services', 'service', 'digital', 'global', 'consulting', 'consultancy', 'international', 'company', 'holding',
        'holdings', 'labs', 'lab', 'studio', 'studios', 'it', 'data', 'cloud', 'smart', 'development', 'engineering',
        'partners', 'ventures', 'networks', 'media', 'games', 'logistics', 'team',
        'решения', 'системы', 'технологии', 'группа', 'компания', 'софт', 'сервис', 'сервисы', 'холдинг', 'команда',
        'teknoloji', 'teknolojileri', 'yazılım', 'grup', 'holding', 'bilişim', 'sistemleri', 'çözümleri', 'şirketi',
        'texnologiyalar', 'həllər', 'qrup', 'sistemlər', 'şirkəti',
        'gruppe', 'lösungen', 'systeme', 'technologien',
        '科技', '集团', '软件', '公司',
    ];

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
        $words = self::words($brand);
        if ($words === [] || array_diff(self::foldDotless($words), self::foldDotless(self::GENERIC)) === []) {
            return false; // only generic words: whichever anchor holds, it names no company
        }

        return self::sameStart($words, self::words($crmName))
            || self::prefixes(self::normalised($brand), self::normalised(self::domainLabel($domain)));
    }

    /**
     * The shorter word list is the start of the longer one, word by word, and the brand has MIN_ANCHOR letters/digits.
     *
     * @param  array<int, string>  $brand
     * @param  array<int, string>  $crm
     */
    private static function sameStart(array $brand, array $crm): bool
    {
        $shorter = min(count($brand), count($crm));

        return $shorter > 0 && mb_strlen(implode('', $brand)) >= self::MIN_ANCHOR
            && array_slice($brand, 0, $shorter) === array_slice($crm, 0, $shorter);
    }

    /**
     * ı folded to i, for the generic comparison only: an all-caps "YAZILIM" lowercases to "yazilim", not "yazılım".
     *
     * @param  array<int, string>  $words
     * @return array<int, string>
     */
    private static function foldDotless(array $words): array
    {
        return str_replace('ı', 'i', $words);
    }

    /** One string starts with the other and the shorter has at least MIN_ANCHOR characters. */
    private static function prefixes(string $a, string $b): bool
    {
        [$short, $long] = mb_strlen($a) <= mb_strlen($b) ? [$a, $b] : [$b, $a];

        return mb_strlen($short) >= self::MIN_ANCHOR && str_starts_with($long, $short);
    }

    /**
     * The name's words: lowercased one-to-one, legal forms dropped, split on anything that is not a letter or digit.
     *
     * @return array<int, string>
     */
    private static function words(string $name): array
    {
        $bare = preg_replace(self::LEGAL_FORMS, ' ', HookRules::simpleLower($name)) ?? '';

        return preg_split('/[^\p{L}\p{Nd}]+/u', $bare, -1, PREG_SPLIT_NO_EMPTY) ?: [];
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
