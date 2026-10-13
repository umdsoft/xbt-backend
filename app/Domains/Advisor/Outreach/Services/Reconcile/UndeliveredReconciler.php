<?php

declare(strict_types=1);

namespace App\Domains\Advisor\Outreach\Services\Reconcile;

use App\Domains\Advisor\Outreach\Models\Company;
use App\Domains\Advisor\Outreach\Models\Contact;
use App\Domains\Advisor\Outreach\Models\Message;
use App\Domains\Advisor\Outreach\Services\AuditLogger;
use App\Domains\Advisor\Outreach\Services\Letters\LetterTemplates;
use App\Domains\Advisor\Outreach\Services\SeriesService;
use App\Domains\Advisor\Outreach\Services\StageMachine;
use App\Domains\Advisor\Outreach\Support\Actor;
use App\Domains\Advisor\Outreach\Support\RuleViolation;
use App\Domains\Advisor\Outreach\Support\Stage;
use App\Domains\Advisor\Outreach\Support\TakenBack;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Applies LeadPlanner's plan to every lead the outage touched (outreach:reconcile-undelivered, 2026-10-09).
 *
 * One transaction per lead (its contacts together, because the reset back to verified is decided per lead), with
 * the lead's row locked and the plan made again under the lock. A dry run takes exactly the same path and rolls each
 * transaction back, so its counts are the real run's. Every change is audited as the system: message.undelivered /
 * message.cancelled per letter (the reason is also in last_error), series.follow_up_drafted per draft
 * (SeriesService), company.stage_changed per reset (StageMachine), and one reconcile.undelivered summary for a run
 * that changed something. Drafts only: nothing is approved, scheduled for sending or sent here.
 */
final class UndeliveredReconciler
{
    public const DRAFT_REASON = 'reconcile_undelivered';

    public function __construct(
        private readonly LeadPlanner $planner,
        private readonly SeriesService $series,
        private readonly StageMachine $stages,
        private readonly AuditLogger $audit,
    ) {}

    /**
     * Leads that may take part: a letter marked sent in the window, an approved letter without the portal link, or a
     * first letter released by hand. LeadPlanner decides what (if anything) changes.
     *
     * @return list<string>
     */
    public function candidates(ReconcileWindow $window): array
    {
        $contacts = Message::query()->sequenceLetters()->select('contact_id')->where(fn (Builder $q) => $q
            ->where(fn (Builder $sent) => $sent->where('status', Message::SENT)
                ->where('sent_at', '>=', $window->from->format('Y-m-d H:i:sP'))->where('sent_at', '<', $window->to->format('Y-m-d H:i:sP')))
            ->orWhere(fn (Builder $approved) => $approved->where('status', Message::APPROVED)->where('body', 'not like', '%'.LetterTemplates::PORTAL_MARK.'%'))
            ->orWhere(fn (Builder $released) => $released->where('sequence_step', 1)->where('status', Message::SENT)
                ->whereIn(DB::raw('lower(message_id_header)'), $window->deliveredIds())));

        return Contact::query()->whereIn('id', $contacts)->orderBy('company_id')->distinct()->pluck('company_id')
            ->map(fn ($id): string => (string) $id)->values()->all();
    }

    /**
     * Letters not sent yet whose text lacks the portal link: approved ones the run leaves (leads letters may not go to,
     * cancel-only countries) and drafts (a person approves, edits or rejects them).
     *
     * @return array{approved: int, draft: int}
     */
    public function withoutLink(): array
    {
        $counts = Message::query()->sequenceLetters()->whereIn('status', [Message::APPROVED, Message::DRAFT])
            ->where('body', 'not like', '%'.LetterTemplates::PORTAL_MARK.'%')
            ->selectRaw('status, count(*) as n')->groupBy('status')->pluck('n', 'status');

        return ['approved' => (int) ($counts[Message::APPROVED] ?? 0), 'draft' => (int) ($counts[Message::DRAFT] ?? 0)];
    }

    /** Message-IDs of the delivered file that the CRM knows. */
    public function knownIds(ReconcileWindow $window): int
    {
        return $window->listedIds() === [] ? 0 : Message::query()->whereIn(DB::raw('lower(message_id_header)'), $window->listedIds())->count();
    }

    public function run(ReconcileWindow $window, bool $dryRun, Carbon $now): ReconcileReport
    {
        $report = new ReconcileReport;
        $db = DB::connection('advisor');

        foreach ($this->candidates($window) as $companyId) {
            $db->beginTransaction();
            try {
                $rows = $this->reconcileLead($companyId, $window, $now);
                $dryRun ? $db->rollBack() : $db->commit();
                $report->add($rows);
            } catch (Throwable $e) {
                $db->rollBack();
                report($e);
                $report->error($companyId, $e->getMessage());
            }
        }

        if (! $dryRun && $report->changes() > 0) {
            $this->audit->log(Actor::system(), 'reconcile.undelivered', 'reconcile', null, [
                'from' => $window->from->toIso8601String(),
                'to' => $window->to->toIso8601String(),
                'delivered_file' => ['delivered' => count($window->deliveredIds()), 'listed' => count($window->listedIds()), 'known' => $this->knownIds($window)],
                'cancel_only' => $window->cancelOnly,
            ] + $report->toPayload());
        }

        return $report;
    }

    /** @return list<array{company: string, country: string, email: string, step: string, action: string}> */
    private function reconcileLead(string $companyId, ReconcileWindow $window, Carbon $now): array
    {
        $company = Company::query()->with('country')->whereKey($companyId)->lockForUpdate()->first();
        if ($company === null) {
            return [];
        }
        $plan = $this->planner->plan($company, $window, $now);
        $row = fn (?Contact $contact, ?int $step, string $action): array => [
            'company' => (string) $company->name,
            'country' => (string) ($company->country_code ?? '-'),
            'email' => (string) ($contact?->email ?? '-'),
            'step' => $step === null ? '-' : (string) $step,
            'action' => $action,
        ];

        $rows = [];
        foreach ($plan->cancels as $cancel) {
            $rows[] = $row($cancel['contact'], $cancel['message']->sequence_step, $this->cancel($cancel['message'], $cancel['reason']) ? $cancel['action'] : 'skipped:changed');
        }
        foreach ($plan->drafts as $draft) {
            $step = $draft['previous']->sequence_step + 1;
            try {
                $this->series->draftFollowUp(Actor::system(), $draft['previous'], $draft['letter'], $draft['scheduled_for'], self::DRAFT_REASON);
                $rows[] = $row($draft['contact'], $step, LeadPlan::FOLLOW_UP_DRAFT);
            } catch (RuleViolation $e) {
                $rows[] = $row($draft['contact'], $step, 'no_draft:'.($e->context['check'] ?? $e->reason));
            }
        }
        foreach ($plan->notes as $note) {
            $rows[] = $row($note['contact'], $note['step'], $note['action']);
        }
        if ($plan->reset !== null) {
            $this->stages->apply(Actor::system(), $company, Stage::VERIFIED, StageMachine::UNDELIVERED_RESET);
            $rows[] = $row(null, null, $plan->reset);
        }

        return $rows;
    }

    /** Cancels a letter still in the status it was planned in (history kept: text, sent_at); false if it changed. */
    private function cancel(Message $message, string $reason): bool
    {
        $changed = Message::query()->whereKey($message->id)->where('status', $message->status)
            ->update(['status' => Message::CANCELLED, 'last_error' => $reason]);
        if ($changed !== 1) {
            return false;
        }

        $this->audit->log(Actor::system(), $reason === TakenBack::UNDELIVERED ? 'message.undelivered' : 'message.cancelled', 'message', $message->id, array_filter([
            'reason' => $reason,
            'step' => $message->sequence_step,
            'from_status' => $message->status,
            'series_id' => $message->series_id,
            'sent_at' => $message->sent_at?->toIso8601String(),
            'message_id_header' => $message->message_id_header,
        ], static fn ($v): bool => $v !== null));

        return true;
    }
}
