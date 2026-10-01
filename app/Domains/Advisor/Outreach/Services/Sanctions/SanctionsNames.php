<?php

declare(strict_types=1);

namespace App\Domains\Advisor\Outreach\Services\Sanctions;

use App\Domains\Advisor\Outreach\Services\Letters\HookRules;
use App\Domains\Advisor\Outreach\Services\Pipeline\BrandName;
use Normalizer;

/**
 * How the sanctions screening compares names (brief 2026-10-01, review fix round 1). Both sides — our leads and the
 * sanctioned names — go through the same normalise():
 * - Unicode NFC, then the simple one-to-one lowercase of BrandName/HookRules;
 * - legal forms dropped: BrandName::LEGAL_FORMS (LLC, Ltd, GmbH, JSC, ООО, АО, A.Ş. …);
 * - diacritics folded (fold()): compatibility decomposition (NFKD), combining marks removed, the letters that do not
 *   decompose mapped (FOLD: ı→i, ə→e, ß→ss, ø→o …), recomposed; so "ÖZKAYA OTOMOTİV" meets the ASCII listing
 *   "OZKAYA OTOMOTIV" and "Ёлка" meets "Елка";
 * - letters and digits of any script kept, everything else a space; the short legal forms in SHORT_LEGAL_FORMS
 *   (B.V. as "bv", plc, AG, AB, Oy, ТОВ …) dropped as tokens.
 * There is no transliteration: "ООО Ромашка" and "Romashka LLC" never meet (a documented limitation; OpenSanctions
 * lists most entities under their names in several scripts). Chinese and Japanese names are one token each (no word
 * segmentation). The folding needs PHP's intl extension (Normalizer); without it nothing is screened (available()).
 *
 * A distinctive token has at least MIN_DISTINCTIVE characters and is not generic: BrandName::GENERIC plus the
 * spelled-out legal forms, filler and connector words in EXTRA_GENERIC ("Limited Liability Company", "Sanayi ve
 * Ticaret", "S and D"), folded like the names. The specific join of a name is its non-generic tokens joined without
 * spaces ("VTB Software" → "vtb", "Almaz-Antey Group" → "almazantey").
 * The normalised strings are stored in the index: a change here needs SanctionsIndex::FORMAT raised.
 */
final class SanctionsNames
{
    public const MIN_DISTINCTIVE = 4;

    /** Short legal forms as they are left after tokenising (dotted "B.V." becomes "b v" and stays). */
    private const SHORT_LEGAL_FORMS = [
        'bv', 'nv', 'sa', 'srl', 'sarl', 'sas', 'plc', 'pty', 'co', 'kg', 'ag', 'ab', 'oy', 'oyj', 'as', 'asa', 'aps',
        'spa', 'kft', 'sro', 'bhd', 'sdn', 'pte', 'lda', 'ltda', 'gk', 'kk', 'tov', 'тов', 'пат', 'прат', 'пп', 'фгуп',
        'гуп', 'нпо', 'нпп', 'ано',
    ];

    /** Spelled-out legal forms, filler and connector words of company names: never distinctive, never counted as extra. */
    private const EXTRA_GENERIC = [
        'liability', 'limited', 'joint', 'stock', 'public', 'closed', 'open', 'private', 'partnership', 'corporation',
        'incorporated', 'enterprise', 'enterprises', 'industries', 'industrial', 'trading', 'general', 'unitary',
        'federal', 'state', 'national',
        'общество', 'ограниченной', 'ответственностью', 'акционерное', 'публичное', 'непубличное', 'закрытое',
        'открытое', 'предприятие', 'государственное', 'унитарное', 'федеральное', 'корпорация',
        'товариство', 'обмеженою', 'відповідальністю', 'акціонерне', 'приватне', 'публічне', 'підприємство', 'державне',
        'anonim', 'ticaret', 'sanayi', 'sanayii',
        'and', 'und', 'the', 'of', 've', 'et', 'и', 'та',
    ];

    /** Letters that do not decompose under NFKD, after lowercasing (İ and Ё listed too, should the input not be lower). */
    private const FOLD = [
        'ı' => 'i', 'İ' => 'i', 'ə' => 'e', 'ß' => 'ss', 'ø' => 'o', 'æ' => 'ae', 'œ' => 'oe', 'ł' => 'l', 'đ' => 'd',
        'ð' => 'd', 'þ' => 'th', 'ħ' => 'h', 'ŧ' => 't', 'ё' => 'е', 'Ё' => 'е',
    ];

    /** Second-level labels under a two-letter country TLD: foo.co.uk and bar.com.tr register "foo" and "bar". */
    private const SECOND_LEVEL = ['co', 'com', 'net', 'org', 'gov', 'edu', 'ac', 'ltd', 'plc', 'biz', 'info', 'or', 'ne', 'go', 'gen', 'web'];

    /** @var array<string, true>|null */
    private static ?array $generic = null;

    /** @var array<string, true>|null */
    private static ?array $shortForms = null;

    /** Names can be folded (PHP intl). Without it the screening must not run: a lead would be cleared unfolded. */
    public static function available(): bool
    {
        return class_exists(Normalizer::class);
    }

    /** @throws SanctionsDataUnavailable without PHP intl */
    public static function normalise(string $name): string
    {
        if (! self::available()) {
            throw new SanctionsDataUnavailable('the PHP intl extension (Normalizer) is required to compare names');
        }
        $name = Normalizer::normalize($name, Normalizer::FORM_C) ?: $name;
        $bare = preg_replace(BrandName::LEGAL_FORMS, ' ', HookRules::simpleLower($name)) ?? '';
        $bare = preg_replace('/[^\p{L}\p{Nd}]+/u', ' ', self::fold($bare)) ?? '';
        self::$shortForms ??= array_fill_keys(self::SHORT_LEGAL_FORMS, true);
        $tokens = array_filter(explode(' ', $bare), static fn (string $t): bool => $t !== '' && ! isset(self::$shortForms[$t]));

        return implode(' ', $tokens);
    }

    /** Diacritics removed: NFKD, combining marks dropped, FOLD, NFC (Hangul and the like recompose), lowercased. */
    public static function fold(string $text): string
    {
        $decomposed = Normalizer::normalize($text, Normalizer::FORM_KD) ?: $text;
        $bare = strtr(preg_replace('/\p{M}+/u', '', $decomposed) ?? $decomposed, self::FOLD);

        return HookRules::simpleLower(Normalizer::normalize($bare, Normalizer::FORM_C) ?: $bare);
    }

    /** @return list<string> the tokens of a normalise()d name */
    public static function tokens(string $normalised): array
    {
        return $normalised === '' ? [] : explode(' ', $normalised);
    }

    /**
     * @param  list<string>  $tokens
     * @return list<string> unique, at least MIN_DISTINCTIVE characters, not generic
     */
    public static function distinctive(array $tokens): array
    {
        $out = [];
        foreach ($tokens as $token) {
            if (mb_strlen($token) >= self::MIN_DISTINCTIVE && ! self::isGeneric($token)) {
                $out[$token] = true;
            }
        }

        return array_map('strval', array_keys($out)); // numeric keys come back as int
    }

    /**
     * The non-generic tokens joined without spaces ('' when all are generic).
     *
     * @param  list<string>  $tokens
     */
    public static function specificJoin(array $tokens): string
    {
        return implode('', array_filter($tokens, static fn (string $t): bool => ! self::isGeneric($t)));
    }

    /** $token is a normalise()d token; the generic words are folded the same way. */
    public static function isGeneric(string $token): bool
    {
        if (self::$generic === null) {
            $words = array_map(static fn (string $w): string => self::fold($w), array_merge(BrandName::GENERIC, self::EXTRA_GENERIC));
            self::$generic = array_fill_keys($words, true);
        }

        return isset(self::$generic[$token]);
    }

    /**
     * The label a domain was registered under: "exadel" from exadel.com, www.exadel.com, app.exadel.com,
     * exadel.co.uk. No public-suffix list: a second-level label from SECOND_LEVEL under a two-letter TLD counts
     * as part of the suffix.
     */
    public static function registrableLabel(string $domain): string
    {
        $host = preg_replace('/^www\./', '', HookRules::simpleLower(trim($domain))) ?? '';
        $labels = array_values(array_filter(explode('.', $host), static fn (string $l): bool => $l !== ''));
        $n = count($labels);
        if ($n <= 1) {
            return $labels[0] ?? '';
        }
        $suffixed = $n >= 3 && strlen($labels[$n - 1]) === 2 && in_array($labels[$n - 2], self::SECOND_LEVEL, true);

        return $labels[$suffixed ? $n - 3 : $n - 2];
    }
}
