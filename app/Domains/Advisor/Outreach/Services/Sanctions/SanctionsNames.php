<?php

declare(strict_types=1);

namespace App\Domains\Advisor\Outreach\Services\Sanctions;

use App\Domains\Advisor\Outreach\Services\Letters\HookRules;
use App\Domains\Advisor\Outreach\Services\Pipeline\BrandName;
use Normalizer;

/**
 * How the sanctions screening compares names (brief 2026-10-01). Both sides — our leads and the sanctioned names —
 * go through the same normalise():
 * - Unicode NFC, then the simple one-to-one lowercase of BrandName/HookRules;
 * - legal forms dropped: BrandName::LEGAL_FORMS (LLC, Ltd, GmbH, JSC, ООО, АО, A.Ş. …) and the short forms in
 *   SHORT_LEGAL_FORMS (B.V. as "bv", plc, AG, AB, Oy, ТОВ …);
 * - letters and digits of any script kept, everything else a space, combining marks dropped, spaces collapsed.
 * There is no transliteration: "ООО Ромашка" and "Romashka LLC" never meet (a documented limitation; OpenSanctions
 * lists most entities under their names in several scripts). Chinese and Japanese names are one token each (no word
 * segmentation).
 *
 * A distinctive token has at least MIN_DISTINCTIVE characters and is not generic: BrandName::GENERIC plus the
 * spelled-out legal forms and filler words in EXTRA_GENERIC ("Limited Liability Company", "Sanayi ve Ticaret").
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

    /** Spelled-out legal forms and filler words of company names: never distinctive, never counted as extra. */
    private const EXTRA_GENERIC = [
        'liability', 'limited', 'joint', 'stock', 'public', 'closed', 'open', 'private', 'partnership', 'corporation',
        'incorporated', 'enterprise', 'enterprises', 'industries', 'industrial', 'trading', 'general', 'unitary',
        'federal', 'state', 'national',
        'общество', 'ограниченной', 'ответственностью', 'акционерное', 'публичное', 'непубличное', 'закрытое',
        'открытое', 'предприятие', 'государственное', 'унитарное', 'федеральное', 'корпорация',
        'товариство', 'обмеженою', 'відповідальністю', 'акціонерне', 'приватне', 'публічне', 'підприємство', 'державне',
        'anonim', 'ticaret', 'sanayi', 'sanayii',
    ];

    /** Second-level labels under a two-letter country TLD: foo.co.uk and bar.com.tr register "foo" and "bar". */
    private const SECOND_LEVEL = ['co', 'com', 'net', 'org', 'gov', 'edu', 'ac', 'ltd', 'plc', 'biz', 'info', 'or', 'ne', 'go', 'gen', 'web'];

    /** @var array<string, true>|null */
    private static ?array $generic = null;

    /** @var array<string, true>|null */
    private static ?array $shortForms = null;

    public static function normalise(string $name): string
    {
        if (class_exists(Normalizer::class)) {
            $name = Normalizer::normalize($name, Normalizer::FORM_C) ?: $name;
        }
        $bare = preg_replace(BrandName::LEGAL_FORMS, ' ', HookRules::simpleLower($name)) ?? '';
        $bare = preg_replace('/[^\p{L}\p{M}\p{Nd}]+/u', ' ', $bare) ?? '';
        $bare = preg_replace('/\p{M}+/u', '', $bare) ?? '';
        self::$shortForms ??= array_fill_keys(self::SHORT_LEGAL_FORMS, true);
        $tokens = array_filter(explode(' ', $bare), static fn (string $t): bool => $t !== '' && ! isset(self::$shortForms[$t]));

        return implode(' ', $tokens);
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

    /** ı folded to i for the comparison, as in BrandName: an all-caps "YAZILIM" lowercases to "yazilim". */
    public static function isGeneric(string $token): bool
    {
        if (self::$generic === null) {
            $words = str_replace('ı', 'i', array_merge(BrandName::GENERIC, self::EXTRA_GENERIC));
            self::$generic = array_fill_keys($words, true);
        }

        return isset(self::$generic[str_replace('ı', 'i', $token)]);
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
