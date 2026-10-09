<?php

declare(strict_types=1);

namespace App\Domains\Advisor\Outreach\Services\Letters;

use InvalidArgumentException;

/**
 * The owner-approved letter texts (resources/outreach/letters/{lang}.php) and
 * the one way to compose a 3-step series from them (spec 2026-09-29 §6).
 *
 * Only the greeting name, the company name and the hook sentence change per
 * company; everything else is fixed text. A language is used by the pipeline
 * only while its fingerprint equals the one the owner approved
 * (config outreach.pipeline.approved_templates), so an edited text is never
 * mailed before it is approved again.
 */
final class LetterTemplates
{
    public const LANGUAGES = ['en', 'ru', 'tr', 'az', 'de', 'zh'];

    /** The investment portal every letter links to, the same English page in every language (owner decision 2026-10-09). */
    public const PORTAL_URL = 'https://it.digital-xorazm.uz/en/';

    /** What a body must contain to count as carrying the portal link (scheme-less, so an edited "http://" still counts). */
    public const PORTAL_MARK = 'it.digital-xorazm.uz/en/';

    /** The template lines that carry the link, one per letter of the series. */
    public const PORTAL_LINES = ['portal', 'followup_portal', 'last_note_portal'];

    public const INDUSTRIES = ['software', 'outsourcing', 'bpo_kpo', 'logistics_dispatch', 'agro_it', 'gamedev', 'other'];

    /** Industries pitched as an operations centre; the rest as an engineering team. */
    private const OPERATIONS = ['bpo_kpo', 'logistics_dispatch'];

    /** Words that make a contact "name" a role or mailbox rather than a person. */
    private const NOT_A_PERSON = [
        'team', 'info', 'sales', 'support', 'office', 'contact', 'contacts', 'admin', 'hr', 'marketing',
        'hello', 'mail', 'careers', 'jobs', 'press', 'reception', 'команда', 'отдел', 'ekibi', 'komandası',
    ];

    /** @var array<string, array<string, mixed>> */
    private static array $cache = [];

    public static function has(string $lang): bool
    {
        return in_array($lang, self::LANGUAGES, true);
    }

    /** @return array<string, mixed> */
    public static function texts(string $lang): array
    {
        if (! self::has($lang)) {
            throw new InvalidArgumentException("No letter template for language {$lang}.");
        }

        return self::$cache[$lang] ??= require base_path("resources/outreach/letters/{$lang}.php");
    }

    public static function fingerprint(string $lang): string
    {
        return hash('sha256', json_encode(self::texts($lang), JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
    }

    public static function isApproved(string $lang): bool
    {
        $approved = (array) config('outreach.pipeline.approved_templates', []);

        return self::has($lang) && isset($approved[$lang]) && hash_equals((string) $approved[$lang], self::fingerprint($lang));
    }

    /** @return array<int, string> */
    public static function approvedLanguages(): array
    {
        return array_values(array_filter(self::LANGUAGES, static fn (string $lang): bool => self::isApproved($lang)));
    }

    public static function industryKey(?string $industry): string
    {
        return in_array($industry, self::INDUSTRIES, true) ? $industry : 'other';
    }

    public static function track(string $industry): string
    {
        return in_array($industry, self::OPERATIONS, true) ? 'operations' : 'engineering';
    }

    /** One line, no template braces, single spaces. */
    public static function clean(string $value): string
    {
        return trim(preg_replace('/\s+/u', ' ', str_replace(['{', '}'], '', $value)) ?? '');
    }

    /** The contact's name when it names a person; null for roles, mailboxes and the company itself. */
    public static function personName(?string $fullName, string $company): ?string
    {
        $name = self::clean((string) $fullName);
        if ($name === '' || mb_strtolower($name) === mb_strtolower(self::clean($company))
            || preg_match('/\p{L}{2,}/u', $name) !== 1 || preg_match('/[@\d]/u', $name) === 1) {
            return null;
        }
        $words = preg_split('/[\s._-]+/u', mb_strtolower($name)) ?: [];

        return array_intersect($words, self::NOT_A_PERSON) === [] ? $name : null;
    }

    public static function greeting(string $lang, ?string $person, string $company): string
    {
        $t = self::texts($lang);

        return $person !== null
            ? strtr($t['greeting_person'], ['{name}' => $person])
            : strtr($t['greeting_team'], ['{company}' => $company]);
    }

    /** The deterministic sentence used when there are no usable facts (spec §6.1). */
    public static function fallbackHook(string $lang, string $company, string $industry): string
    {
        $t = self::texts($lang);

        return strtr($t['fallback_hook'], [
            '{company}' => self::clean($company),
            '{phrase}' => $t['industries'][self::industryKey($industry)]['phrase'],
        ]);
    }

    public static function closing(string $lang): string
    {
        return self::texts($lang)['closing'];
    }

    /** @return array<int, string> the language's portal-link lines (template text, not a signature) */
    public static function portalLines(string $lang): array
    {
        $t = self::texts($lang);

        return array_map(static fn (string $key): string => (string) $t[$key], self::PORTAL_LINES);
    }

    /** Whether a letter body carries the portal link. */
    public static function hasPortalLink(string $body): bool
    {
        return str_contains($body, self::PORTAL_MARK);
    }

    /** @return array<int, array{subject: string, body: string}> steps 1..3 */
    public static function series(string $lang, LetterVars $vars): array
    {
        $t = self::texts($lang);
        $industryKey = self::industryKey($vars->industry);
        $industry = $t['industries'][$industryKey];
        $company = self::clean($vars->company);
        $greeting = self::greeting($lang, $vars->person !== null ? self::clean($vars->person) : null, $company);
        $join = $lang === 'zh' ? '' : ' ';
        $subject = strtr($industry['subject'], ['{company}' => $company]);

        $first = implode("\n\n", [
            $greeting,
            $t['intro'],
            self::clean($vars->hook).$join.strtr($t['invitation_sentence'], ['{invitation}' => $industry['invitation']]),
            $t['offer_heading']."\n".implode("\n", $t['offer']),
            $t['portal'],
            $t['cta'],
            $t['closing'],
        ]);
        $second = implode("\n\n", [
            $greeting,
            strtr($t['followup'], ['{company}' => $company]),
            $t['angles'][self::track($industryKey)],
            $t['followup_portal'],
            $t['followup_cta'],
            $t['closing'],
        ]);
        $third = implode("\n\n", [$greeting, $t['last_note'], $t['last_note_portal'], $t['thanks'], $t['closing']]);

        return [
            ['subject' => $subject, 'body' => $first],
            ['subject' => 'Re: '.$subject, 'body' => $second],
            ['subject' => 'Re: '.$subject, 'body' => $third],
        ];
    }
}
