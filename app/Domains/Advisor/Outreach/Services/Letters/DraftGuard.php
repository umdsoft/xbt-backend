<?php

declare(strict_types=1);

namespace App\Domains\Advisor\Outreach\Services\Letters;

use App\Domains\Advisor\Outreach\Services\SeriesService;

/**
 * Last check of a composed 3-step series before it becomes drafts
 * (spec 2026-09-29 §6.4). Anything it reports parks the lead for a person.
 */
final class DraftGuard
{
    /** Lines at the end of a body where a signature would sit; the template adds it, the body must not. */
    private const TAIL_LINES = 6;

    /**
     * @param  array<int, array{subject?: string, body?: string}>  $series
     * @return array<int, string> problem codes; empty = acceptable
     */
    public static function problems(string $language, array $series, string $company): array
    {
        $problems = [];
        if (! LetterTemplates::isApproved($language)) {
            $problems[] = 'template_not_approved';
        }
        if (count($series) !== 3) {
            $problems[] = 'not_three_steps';
        }
        $companyEmpty = trim($company) === '';
        if ($companyEmpty) {
            $problems[] = 'company_empty';
        }

        $closing = LetterTemplates::has($language) ? LetterTemplates::closing($language) : '';
        // The template's own portal-link lines sit near the end on purpose; any other link there is a signature.
        $portalLines = LetterTemplates::has($language) ? LetterTemplates::portalLines($language) : [];
        foreach (array_values($series) as $i => $letter) {
            $step = 'step'.($i + 1);
            $subject = (string) ($letter['subject'] ?? '');
            $body = (string) ($letter['body'] ?? '');

            if (mb_strlen($subject) < 3 || mb_strlen($subject) > SeriesService::SUBJECT_MAX) {
                $problems[] = "{$step}:subject_length";
            }
            if (! $companyEmpty && mb_stripos($subject, $company) === false) {
                $problems[] = "{$step}:subject_without_company";
            }
            if (mb_strlen($body) < 20 || mb_strlen($body) > SeriesService::BODY_MAX) {
                $problems[] = "{$step}:body_length";
            }
            if (preg_match('/[{}]/u', $subject.$body) === 1) {
                $problems[] = "{$step}:placeholder_left";
            }
            if ($closing === '' || ! str_ends_with($body, $closing)) {
                $problems[] = "{$step}:closing_missing";
            }
            $tail = str_replace($portalLines, '', implode("\n", array_slice(explode("\n", $body), -self::TAIL_LINES)));
            if (preg_match('~https?://|www\.|@~iu', $tail) === 1) {
                $problems[] = "{$step}:contact_details_in_signature_area";
            }
        }

        return $problems;
    }
}
