<?php

declare(strict_types=1);

namespace App\Domains\Advisor\Outreach\Services\Tidy;

use App\Domains\Advisor\Outreach\Models\AuditEntry;
use App\Domains\Advisor\Outreach\Models\Company;
use App\Domains\Advisor\Outreach\Services\StageMachine;
use App\Domains\Advisor\Outreach\Support\Actor;
use App\Domains\Advisor\Outreach\Support\RuleViolation;
use App\Domains\Advisor\Outreach\Support\Stage;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;

/**
 * Undoes a bad night of the tidy (`outreach:contacts-tidy --reopen-since=...`): every lead the tidy archived since a
 * moment (audit company.tidy_archived, written by the system) and still in closed_no_contact goes back to found,
 * through StageMachine as the system, audited with reason tidy_reopened. Unlike a person's reopen, this one is not
 * final: the reopen resets stage_changed_at, so those leads wait 3 days and are read again (ContactsTidy::eligible).
 */
final class TidyReopener
{
    public const REASON = 'tidy_reopened';

    public function __construct(private readonly StageMachine $stages) {}

    /**
     * @return array<int, array{company: Company, reason: string}> by name; the reason of the lead's last tidy archive
     */
    public function candidates(Carbon $since): array
    {
        $reasons = AuditEntry::query()
            ->where('action', ContactsTidy::ARCHIVED_AUDIT)->where('entity', 'company')->where('actor', 'system')
            ->where('created_at', '>=', (new AuditEntry)->fromDateTime($since))
            ->orderBy('created_at')->get()
            ->mapWithKeys(fn (AuditEntry $a): array => [(string) $a->entity_id => (string) ($a->payload_json['reason'] ?? '')]);

        return Company::query()->whereIn('id', $reasons->keys())->where('stage', Stage::CLOSED_NO_CONTACT)
            ->orderBy('name')->orderBy('id')->get()
            ->map(fn (Company $c): array => ['company' => $c, 'reason' => $reasons[$c->id]])
            ->all();
    }

    /**
     * @param  array<int, array{company: Company, reason: string}>  $candidates
     * @return int the leads moved back to found (one that changed meanwhile is left and logged)
     */
    public function reopen(array $candidates): int
    {
        $reopened = 0;
        foreach ($candidates as $candidate) {
            try {
                $this->stages->move(Actor::system(), $candidate['company']->id, Stage::FOUND, self::REASON);
                $reopened++;
            } catch (RuleViolation $e) {
                Log::info('outreach.tidy.reopen_skipped', ['company' => $candidate['company']->id, 'reason' => $e->reason]);
            }
        }

        return $reopened;
    }
}
