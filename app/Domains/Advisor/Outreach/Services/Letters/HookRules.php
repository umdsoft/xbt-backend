<?php

declare(strict_types=1);

namespace App\Domains\Advisor\Outreach\Services\Letters;

/**
 * Deterministic checks of the one AI-written sentence (spec 2026-09-29 §6.4).
 * The AI-node runs the same rules before answering; the server runs them again
 * because it does not trust the node. Keep both in step (ai-node outreach/checks.py).
 */
final class HookRules
{
    public const MIN_WORDS = 12;

    public const MAX_WORDS = 45;

    public const MIN_ZH_CHARS = 20;

    public const MAX_ZH_CHARS = 110;

    private const CYRILLIC = '/[\x{0400}-\x{04FF}]/u';

    private const HAN = '/[\x{4E00}-\x{9FFF}]/u';

    /** @var array<string, string> rule => pattern, checked against the raw hook text */
    private const BANNED = [
        'url' => '~https?://|www\.~iu',
        'email' => '~[^\s@]+@[^\s@]+\.[^\s@]+~u',
        'place' => '~uzbek|usbek|özbek|özbək|узбек|乌兹别克|khorezm|xorazm|xarəzm|harezm|хорезм|хоразм|choresm|花拉子模~iu',
        'offer' => '~\bit[\s-]*park\b|\bzero[\s-]*risk\b~iu',
        'tax' => '~\btax(?:es|ation)?\b|налог|vergi|steuer|税~iu',
        'praise' => '~award[- ]winning|world[- ]class|\bleading\b|innovative|лидер|ведущ|инновацион|öncü|\blider|ödüllü|yenilikçi|führend|preisgekrönt|innovativ|领先|屡获殊荣|创新~iu',
    ];

    /** Checked against the hook text after thousands-grouping normalisation, so a plain grouped count (e.g. "1 000 000 downloads") does not read as a phone number. */
    private const PHONE = '~\+?\d[\d\s().-]{7,}\d~u';

    /** Banned rules that are contact details; the other rules are banned words. */
    private const CONTACT_RULES = ['url', 'email', 'phone'];

    private const WORD_RULES = ['place', 'offer', 'tax', 'praise'];

    /** A letter or a digit: the name is stripped only where neither sits right before or after it. */
    private const NOT_AFTER_WORD = '(?<![\p{L}\p{N}])';

    private const NOT_BEFORE_WORD = '(?![\p{L}\p{N}])';

    /** @return array<int, string> problem codes; empty = acceptable */
    public static function problems(string $hook, string $language, string $company, string $factsText): array
    {
        $h = trim($hook);
        if ($h === '' || preg_match('/[\r\n]/', $h) === 1) {
            return ['empty_or_multiline'];
        }

        $problems = [];
        $length = $language === 'zh' ? mb_strlen($h) : count(preg_split('/\s+/u', $h) ?: []);
        [$min, $max] = $language === 'zh' ? [self::MIN_ZH_CHARS, self::MAX_ZH_CHARS] : [self::MIN_WORDS, self::MAX_WORDS];
        if ($length < $min || $length > $max) {
            $problems[] = "length:{$length}";
        }
        if (preg_match('/[.。]$/u', $h) !== 1) {
            $problems[] = 'no_final_stop';
        }
        if (! self::scriptMatches(self::withoutCompany($h, $company), $language)) {
            $problems[] = 'wrong_language';
        }
        if (trim($company) === '') {
            $problems[] = 'company_empty';
        } elseif (mb_stripos(self::squash($h), self::squash($company)) === false) {
            $problems[] = 'company_name_missing';
        }
        $known = self::numbers($factsText);
        foreach (self::numbers($h) as $number) {
            if (! in_array($number, $known, true)) {
                $problems[] = "number_not_in_facts:{$number}";
            }
        }
        foreach (self::bannedHits($h) as $rule) {
            $problems[] = "banned:{$rule}";
        }

        return $problems;
    }

    /** A URL, an email address or a phone number (same as checks.has_contact_details on the node). */
    public static function hasContactDetails(string $text): bool
    {
        return array_intersect(self::bannedHits($text), self::CONTACT_RULES) !== [];
    }

    /** A banned place, offer, tax or praise word (same as checks.has_banned_words on the node). */
    public static function hasBannedWords(string $text): bool
    {
        return array_intersect(self::bannedHits($text), self::WORD_RULES) !== [];
    }

    /**
     * One-to-one lowercase (MB_CASE_LOWER_SIMPLE; same as checks.simple_lower on the node): "İ" becomes "i" and
     * every character keeps its position, so PHP and Python agree on Turkish İ/ı, and a match found in the
     * lowercased text is at the same character position in the original.
     */
    public static function simpleLower(string $text): string
    {
        return mb_convert_case($text, MB_CASE_LOWER_SIMPLE, 'UTF-8');
    }

    /** @return array<int, string> the banned rules the text breaks, in BANNED order, then phone */
    private static function bannedHits(string $text): array
    {
        $hits = array_keys(array_filter(self::BANNED, static fn (string $pattern): bool => preg_match($pattern, $text) === 1));
        if (preg_match(self::PHONE, self::joinThousands($text)) === 1) {
            $hits[] = 'phone';
        }

        return $hits;
    }

    /**
     * The text with every occurrence of the company name as a whole word removed (case normalised with
     * simpleLower on both sides, any run of spaces inside the name matches), so a Latin brand in a Russian
     * sentence, or a Cyrillic legal name in an English sentence, does not decide the language, while a short
     * name is never cut out of other words. Same as checks.without_company on the node.
     */
    private static function withoutCompany(string $h, string $company): string
    {
        $words = preg_split('/\s+/u', self::simpleLower($company), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        if ($words === []) {
            return $h;
        }
        $name = implode('\s+', array_map(static fn (string $w): string => preg_quote($w, '~'), $words));
        $lower = self::simpleLower($h);
        if (preg_match_all('~'.self::NOT_AFTER_WORD.$name.self::NOT_BEFORE_WORD.'~u', $lower, $m, PREG_OFFSET_CAPTURE) < 1) {
            return $h;
        }

        $out = '';
        $last = 0; // characters, not bytes: simpleLower keeps character positions but not byte lengths
        foreach ($m[0] as [$match, $byte]) {
            $start = mb_strlen(substr($lower, 0, $byte));
            $out .= mb_substr($h, $last, $start - $last).' ';
            $last = $start + mb_strlen($match);
        }

        return $out.mb_substr($h, $last);
    }

    /** Decided by the text outside the company name (see withoutCompany). */
    private static function scriptMatches(string $h, string $language): bool
    {
        $cyrillic = preg_match_all(self::CYRILLIC, $h);
        $han = preg_match_all(self::HAN, $h);

        return match ($language) {
            'ru' => $cyrillic >= 10,
            'zh' => $han >= 10,
            'az' => $cyrillic === 0 && $han === 0 && preg_match('/[əƏ]/u', $h) === 1,
            'tr' => $cyrillic === 0 && $han === 0 && preg_match('/[ğĞıİşŞçÇöÖüÜ]/u', $h) === 1,
            default => $cyrillic === 0 && $han === 0 && preg_match('/[əƏ]/u', $h) === 0,
        };
    }

    private static function squash(string $s): string
    {
        return mb_strtolower(trim(preg_replace('/\s+/u', ' ', $s) ?? ''));
    }

    /**
     * Digit groups in any script (with /u, \d matches every Unicode digit, like Python's \d on the node, so a
     * fullwidth "２０１０" is a number too); "2 000", "2,000" and "2.000" count as 2000.
     *
     * @return array<int, string>
     */
    private static function numbers(string $s): array
    {
        preg_match_all('/\d+/u', self::joinThousands($s), $m);

        return array_values(array_unique($m[0]));
    }

    /** Removes a space/comma/dot/NBSP/narrow-NBSP sitting between a digit and exactly three following digits, so "2 000", "2,000" and "2.000" all collapse to "2000". */
    private static function joinThousands(string $s): string
    {
        return preg_replace('/(?<=\d)[\s,.\x{00A0}\x{202F}](?=\d{3}(?!\d))/u', '', $s) ?? $s;
    }
}
