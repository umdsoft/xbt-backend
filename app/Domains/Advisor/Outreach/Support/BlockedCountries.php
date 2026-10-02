<?php

declare(strict_types=1);

namespace App\Domains\Advisor\Outreach\Support;

/**
 * Countries whose companies are never written to (owner decision 2026-10-02: Russia and Belarus, sanctions risk).
 * One setting for every check, like LetterTiers: company create/update (CompanyService), the pipeline selections
 * (PipelineQueries, ContactsTidy), drafting (SeriesService), approval (ApprovalService, ApprovalPlanner) and the last
 * gate before a letter leaves (SendGuard). outreach:archive-blocked-countries moves their open leads to
 * closed_restricted, and such a lead is not reopened while its country stays blocked (StageMachine).
 *
 * Config outreach.blocked_countries, env OUTREACH_BLOCKED_COUNTRIES, default "RU,BY".
 */
final class BlockedCountries
{
    /** The `reason` / `check` code of every refusal. */
    public const REASON = 'country_blocked';

    /** @return list<string> upper-case ISO 3166-1 alpha-2 codes (only two letters: ApprovalPlanner puts them in SQL) */
    public static function all(): array
    {
        $codes = config('outreach.blocked_countries');
        if (! is_array($codes)) {
            return ['RU', 'BY']; // an unreadable setting blocks the default countries, never none
        }

        return array_values(array_unique(array_filter(
            array_map(static fn ($code): string => strtoupper(trim((string) $code)), $codes),
            static fn (string $code): bool => preg_match('/^[A-Z]{2}$/', $code) === 1,
        )));
    }

    public static function blocks(?string $countryCode): bool
    {
        return $countryCode !== null && in_array(strtoupper(trim($countryCode)), self::all(), true);
    }

    /** The user-facing reason; names the given country, or every blocked one. */
    public static function refusal(?string $countryCode = null): string
    {
        $named = $countryCode !== null && trim($countryCode) !== '' ? strtoupper(trim($countryCode)) : implode(', ', self::all());

        return 'Бу давлат компаниялари билан ишланмайди (санкция хавфи): '.$named;
    }
}
