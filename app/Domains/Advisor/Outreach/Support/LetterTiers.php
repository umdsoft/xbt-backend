<?php

declare(strict_types=1);

namespace App\Domains\Advisor\Outreach\Support;

/**
 * The ICP tiers that may receive letters — drafted (SeriesService and the
 * local-AI pipeline), approved (ApprovalService, ApprovalPlanner) and sent
 * (SendGuard). One setting so the four checks can never disagree: a letter
 * drafted for a tier that approval or sending refuses would be stuck.
 *
 * Owner decision 2026-09-30: tier C too (config outreach.letter_tiers,
 * env OUTREACH_LETTER_TIERS, default "A,B,C").
 */
final class LetterTiers
{
    /** @return list<string> */
    public static function all(): array
    {
        $tiers = config('outreach.letter_tiers');

        return is_array($tiers) ? array_values($tiers) : ['A', 'B'];
    }

    public static function allows(?string $tier): bool
    {
        return $tier !== null && in_array($tier, self::all(), true);
    }

    /** The user-facing reason when a lead's tier may not receive letters. */
    public static function refusal(): string
    {
        return 'Фақат '.implode(', ', self::all()).' тоифадаги лидларга хат юборилади.';
    }
}
