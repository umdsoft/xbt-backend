<?php

declare(strict_types=1);

namespace App\Domains\Advisor\Outreach\Services;

use App\Domains\Advisor\Outreach\Models\Company;
use App\Domains\Advisor\Outreach\Models\Contact;
use App\Domains\Advisor\Outreach\Models\Message;
use App\Domains\Advisor\Outreach\Support\Actor;
use App\Domains\Advisor\Outreach\Support\BlockedCountries;
use App\Domains\Advisor\Outreach\Support\RuleViolation;
use App\Domains\Advisor\Outreach\Support\Stage;
use Illuminate\Support\Facades\DB;

/**
 * The only writer of `companies.stage` (PLAN-crm.md §3).
 *
 * Channel rules come from Stage::allows(); this class adds the data
 * preconditions and the audit record.
 */
final class StageMachine
{
    /**
     * The one reason the system moves a lead back to verified (from sent or awaiting_approval): no letter ever reached
     * it, so the pipeline may draft it afresh (outreach:reconcile-undelivered, 2026-10-09). Any other reason is refused.
     */
    public const UNDELIVERED_RESET = 'undelivered_reset';

    /** Stages the system may move back to verified, with UNDELIVERED_RESET only. */
    private const RESETTABLE = [Stage::SENT, Stage::AWAITING_APPROVAL];

    public function __construct(
        private readonly OutreachGate $gate,
        private readonly AuditLogger $audit,
    ) {}

    public function move(Actor $actor, string $companyId, string $to, ?string $reason = null): Company
    {
        $this->gate->require($actor, OutreachGate::MANAGE);

        return DB::connection('advisor')->transaction(function () use ($actor, $companyId, $to, $reason): Company {
            $company = $this->gate->company($actor, $companyId, lock: true);

            return $this->apply($actor, $company, $to, $reason);
        });
    }

    /**
     * Transition an already locked company. For services that change the stage
     * as a side effect inside their own transaction (sanctions hit, unsubscribe).
     */
    public function apply(Actor $actor, Company $company, string $to, ?string $reason = null): Company
    {
        $from = $company->stage;

        if (! in_array($to, Stage::all(), true) || ! Stage::allows($from, $to, $actor->via) || $this->isUnreasonedReset($actor, $from, $to, $reason)) {
            throw new RuleViolation(
                RuleViolation::TRANSITION_NOT_ALLOWED,
                "«{$from}» → «{$to}» ўтиши бу канал орқали мумкин эмас.",
                ['from' => $from, 'to' => $to, 'via' => $actor->via, 'allowed' => Stage::nextFor($from, $actor->via)],
            );
        }

        $this->checkPreconditions($actor, $company, $from, $to);

        $company->forceFill(['stage' => $to, 'stage_changed_at' => now()])->save();

        $this->audit->log($actor, 'company.stage_changed', 'company', $company->id, array_filter([
            'from' => $from,
            'to' => $to,
            'reason' => $reason,
        ], static fn ($v): bool => $v !== null));

        return $company;
    }

    /**
     * Stage::nextFor() less the moves this lead's data refuses up front: a blocked country's lead is not offered a
     * reopen (for the company card's buttons).
     *
     * @return array<int, string>
     */
    public function nextStages(Company $company, string $via): array
    {
        $next = Stage::nextFor($company->stage, $via);

        return $company->stage === Stage::CLOSED_RESTRICTED && BlockedCountries::blocks($company->country_code)
            ? array_values(array_diff($next, [Stage::FOUND]))
            : $next;
    }

    /** A system move back to verified from sent / awaiting_approval for any reason but UNDELIVERED_RESET. */
    private function isUnreasonedReset(Actor $actor, string $from, string $to, ?string $reason): bool
    {
        return $actor->via === Stage::VIA_SYSTEM && $to === Stage::VERIFIED
            && in_array($from, self::RESETTABLE, true) && $reason !== self::UNDELIVERED_RESET;
    }

    private function checkPreconditions(Actor $actor, Company $company, string $from, string $to): void
    {
        if ($from === Stage::CLOSED_DECLINED && ! $this->gate->actorSeesAll($actor)) {
            throw new RuleViolation(RuleViolation::FORBIDDEN, 'Рад этилган лидни фақат вилоят маслаҳатчиси қайта очади.');
        }

        if ($from === Stage::CLOSED_RESTRICTED && $to !== Stage::BLOCKED_SANCTIONS && BlockedCountries::blocks($company->country_code)) {
            throw new RuleViolation(
                RuleViolation::COUNTRY_BLOCKED,
                BlockedCountries::refusal($company->country_code),
                ['country_code' => $company->country_code],
            );
        }

        if ($from === Stage::SANCTIONS_REVIEW && $to === Stage::VERIFIED && $company->sanctions_status !== 'clear') {
            throw new RuleViolation(
                RuleViolation::TRANSITION_PRECONDITION,
                'Лид «Санкция кўриги»дан фақат «Тоза» деб белгилангач қайтади.',
                ['requires' => 'sanctions_clear'],
            );
        }

        if ($to === Stage::SANCTIONS_REVIEW && $company->sanctions_status !== 'unchecked') {
            throw new RuleViolation(
                RuleViolation::TRANSITION_PRECONDITION,
                '«Санкция кўриги»га фақат санкцияси текширилмаган лид ўтади.',
                ['requires' => 'sanctions_unchecked'],
            );
        }

        if ($to === Stage::VERIFIED && $from === Stage::FOUND && ! $this->hasVerifiedContact($company)) {
            throw new RuleViolation(
                RuleViolation::TRANSITION_PRECONDITION,
                'Камида битта фаол, email тасдиқланган контакт керак.',
                ['requires' => 'verified_active_contact'],
            );
        }

        if ($to === Stage::CLOSED_NO_CONTACT && $this->hasVerifiedEmail($company)) {
            throw new RuleViolation(
                RuleViolation::TRANSITION_PRECONDITION,
                'Email тасдиқланган фаол контакти бор лид «Контакт йўқ» бўлмайди.',
                ['requires' => 'no_verified_email'],
            );
        }

        if ($to === Stage::AWAITING_APPROVAL && ! $this->hasDraft($company)) {
            throw new RuleViolation(
                RuleViolation::TRANSITION_PRECONDITION,
                'Тасдиққа юбориш учун камида битта хат қоралами керак.',
                ['requires' => 'draft_message'],
            );
        }
    }

    private function hasVerifiedContact(Company $company): bool
    {
        return Contact::query()->active()
            ->where('company_id', $company->id)
            ->where('email_status', 'verified')
            ->exists();
    }

    /** An active contact with a verified, non-empty email: something to write to (ContactsTidy::eligible's rule). */
    private function hasVerifiedEmail(Company $company): bool
    {
        return Contact::query()->active()->withVerifiedEmail()->where('company_id', $company->id)->exists();
    }

    private function hasDraft(Company $company): bool
    {
        return Message::query()->sequenceLetters()
            ->where('status', Message::DRAFT)
            ->whereIn('contact_id', Contact::query()->active()->where('company_id', $company->id)->select('id'))
            ->exists();
    }
}
