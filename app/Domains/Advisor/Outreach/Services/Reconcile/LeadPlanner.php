<?php

declare(strict_types=1);

namespace App\Domains\Advisor\Outreach\Services\Reconcile;

use App\Domains\Advisor\Outreach\Models\Company;
use App\Domains\Advisor\Outreach\Models\Contact;
use App\Domains\Advisor\Outreach\Models\Message;
use App\Domains\Advisor\Outreach\Services\Letters\DraftGuard;
use App\Domains\Advisor\Outreach\Services\Letters\LetterTemplates;
use App\Domains\Advisor\Outreach\Services\Letters\LetterVars;
use App\Domains\Advisor\Outreach\Services\Pipeline\DraftStep;
use App\Domains\Advisor\Outreach\Services\SeriesService;
use App\Domains\Advisor\Outreach\Support\BlockedCountries;
use App\Domains\Advisor\Outreach\Support\LetterTiers;
use App\Domains\Advisor\Outreach\Support\Stage;
use App\Domains\Advisor\Outreach\Support\TakenBack;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * Decides what outreach:reconcile-undelivered does to one lead (brief 2026-10-09). Reads only.
 *
 * A contact takes part when it has an undelivered letter, an approved letter without the portal link (allowed leads),
 * or a first letter released by hand whose follow-up lacks the link or is due before its real cadence (allowed leads).
 * Its latest such series decides:
 *  - letter 1 delivered: the undelivered letters and every follow-up not sent yet are cancelled, and ONE follow-up
 *    draft is planned for the next step not delivered, rendered from the current templates, due at the normal cadence
 *    from the real delivery of letter 1 (null once that day has passed). Not for a lead letters may not go to.
 *  - letter 1 not delivered: the undelivered letters and every letter not sent yet are cancelled; once no letter of
 *    the lead went out and none is left open, an allowed lead in sent / awaiting_approval goes back to verified, for
 *    the local-AI pipeline to draft afresh. Nothing is drafted here.
 * A lead letters may not go to (sanctions not clear, blocked or cancel-only country, closed, ...) is only cancelled.
 */
final class LeadPlanner
{
    private const OPEN = [Message::DRAFT, Message::APPROVED];

    public function plan(Company $company, ReconcileWindow $window, Carbon $now): LeadPlan
    {
        $company->loadMissing('country');
        $refusal = self::refusal($company, $window);
        $contacts = Contact::query()->where('company_id', $company->id)->orderBy('created_at')->orderBy('id')->get();
        $letters = Message::query()->sequenceLetters()->whereIn('contact_id', $contacts->pluck('id'))->orderBy('created_at')->orderBy('id')->get();

        [$cancels, $drafts, $notes, $lost] = [[], [], [], false];
        foreach ($contacts as $contact) {
            $part = $this->planContact($company, $refusal, $contact, $letters->where('contact_id', $contact->id)->values(), $window, $now);
            if ($part !== null) {
                [$cancels, $drafts, $notes] = [[...$cancels, ...$part['cancels']], [...$drafts, ...$part['drafts']], [...$notes, ...$part['notes']]];
                $lost = $lost || $part['lost'];
            }
        }
        if (! $lost) {
            return new LeadPlan($company, $cancels, $drafts, $notes);
        }

        [$reset, $note] = $this->resetDecision($company, $refusal, $letters, $cancels, $window);

        return new LeadPlan($company, $cancels, $drafts, $note === null ? $notes : [...$notes, $note], $reset);
    }

    /** Why letters may not go to this lead (the reconcile only cancels then), or null. Mirrors SendGuard. */
    public static function refusal(Company $company, ReconcileWindow $window): ?string
    {
        return match (true) {
            $company->sanctions_status === 'hit' || $company->stage === Stage::BLOCKED_SANCTIONS => 'sanctions_hit',
            Stage::isClosed($company->stage) => 'lead_closed',
            $company->country === null || $company->country->excluded => 'country_excluded',
            BlockedCountries::blocks($company->country_code) => BlockedCountries::REASON,
            in_array(strtoupper((string) $company->country_code), $window->cancelOnly, true) => 'cancel_only_country',
            ! LetterTiers::allows($company->tier) => 'low_tier',
            $company->sanctions_status !== 'clear' => 'sanctions_unchecked',
            default => null,
        };
    }

    /**
     * @param  Collection<int, Message>  $letters  the contact's letters
     * @return array{cancels: list<array<string, mixed>>, drafts: list<array<string, mixed>>, notes: list<array<string, mixed>>, lost: bool}|null
     */
    private function planContact(Company $company, ?string $refusal, Contact $contact, Collection $letters, ReconcileWindow $window, Carbon $now): ?array
    {
        $undelivered = $letters->filter(fn (Message $m): bool => $window->isUndelivered($m));
        $noLink = $refusal !== null ? collect() : $letters->filter(fn (Message $m): bool => $m->status === Message::APPROVED && ! LetterTemplates::hasPortalLink((string) $m->body));
        $misplanned = $refusal !== null ? collect() : $this->misplannedFollowUps($letters, $window, $now);
        $involved = $undelivered->concat($noLink)->concat($misplanned);
        if ($involved->isEmpty()) {
            return null;
        }

        $seriesId = $involved->sortByDesc(fn (Message $m): int => $m->created_at?->getTimestamp() ?? 0)->first()->series_id;
        $first = $seriesId === null ? null : self::live($letters, (string) $seriesId, 1);
        $open = $letters->filter(fn (Message $m): bool => in_array($m->status, self::OPEN, true));
        $gone = $undelivered->map(fn (Message $m): array => self::cancel($m, $contact, TakenBack::UNDELIVERED, LeadPlan::UNDELIVERED))->values()->all();

        if ($first === null || ! $window->isDelivered($first)) {
            $rest = $open->map(fn (Message $m): array => self::supersede($m, $contact, $refusal))->values()->all();

            return ['cancels' => [...$gone, ...$rest], 'drafts' => [], 'notes' => [], 'lost' => true];
        }

        $followUps = $open->filter(fn (Message $m): bool => $m->sequence_step > 1)->map(fn (Message $m): array => self::supersede($m, $contact, $refusal))->values()->all();
        [$draft, $note] = $this->followUp($company, $refusal, $contact, $letters, $first, $window, $now);

        return ['cancels' => [...$gone, ...$followUps], 'drafts' => $draft === null ? [] : [$draft], 'notes' => $note === null ? [] : [$note], 'lost' => false];
    }

    /**
     * ONE follow-up draft for the step after the last delivered letter of letter 1's series, or why not.
     *
     * @param  Collection<int, Message>  $letters
     * @return array{0: ?array<string, mixed>, 1: ?array<string, mixed>}
     */
    private function followUp(Company $company, ?string $refusal, Contact $contact, Collection $letters, Message $first, ReconcileWindow $window, Carbon $now): array
    {
        $previous = $letters->filter(fn (Message $m): bool => $m->series_id === $first->series_id && $window->isDelivered($m))
            ->sortBy('sequence_step')->last();
        $step = $previous->sequence_step + 1;
        $why = fn (string $reason): array => [null, ['contact' => $contact, 'step' => $step, 'action' => 'no_draft:'.$reason]];
        $language = (string) ($first->language ?: 'en');

        if ($refusal !== null) {
            return $why($refusal);
        }
        if ($step > SeriesService::MAX_STEPS) {
            return $why('series_complete');
        }
        if (! LetterTemplates::has($language)) {
            return $why('no_template');
        }

        // The pipeline's own deterministic rendering (steps 2 and 3 have no AI sentence): DraftStep's names, current texts.
        $name = DraftStep::letterName($company);
        $industry = LetterTemplates::industryKey($company->industry);
        $series = LetterTemplates::series($language, new LetterVars(
            $name, $name === '' ? null : DraftStep::person($contact, $name, (string) $company->name), $industry,
            LetterTemplates::fallbackHook($language, $name, $industry),
        ));
        if (array_diff(DraftGuard::problems($language, $series, $name), ['template_not_approved']) !== []) {
            return $why('draft_guard');
        }

        $due = $window->deliveredAt($first)->addDays((int) (((array) config('outreach.send.follow_up_days', []))[$step] ?? 0));

        return [[
            'contact' => $contact,
            'previous' => $previous,
            'letter' => ['subject' => self::replySubject((string) $previous->subject) ?? $series[$step - 1]['subject'], 'body' => $series[$step - 1]['body']],
            'scheduled_for' => $due->greaterThan($now) ? $due : null,
        ], null];
    }

    /**
     * Follow-ups not sent yet of a first letter released by hand after the fix, that lack the portal link or would go
     * before the normal cadence from the real delivery (they were planned from the CRM's sent_at).
     *
     * @param  Collection<int, Message>  $letters
     * @return Collection<int, Message>
     */
    private function misplannedFollowUps(Collection $letters, ReconcileWindow $window, Carbon $now): Collection
    {
        $days = (array) config('outreach.send.follow_up_days', []);

        return $letters->filter(fn (Message $m): bool => $m->sequence_step === 1 && $m->status === Message::SENT && $window->releasedAndDelivered($m))
            ->flatMap(fn (Message $first) => $letters->filter(function (Message $m) use ($first, $window, $now, $days): bool {
                if ($m->series_id !== $first->series_id || $m->sequence_step <= 1 || ! in_array($m->status, self::OPEN, true)) {
                    return false;
                }
                $due = $window->deliveredAt($first)->addDays((int) ($days[$m->sequence_step] ?? 0));

                return ! LetterTemplates::hasPortalLink((string) $m->body)
                    || ($due->greaterThan($now) && ($m->scheduled_for === null || $m->scheduled_for->lessThan($due)));
            }))->values();
    }

    /**
     * @param  Collection<int, Message>  $letters  every letter of the lead
     * @param  list<array<string, mixed>>  $cancels
     * @return array{0: ?string, 1: ?array<string, mixed>}
     */
    private function resetDecision(Company $company, ?string $refusal, Collection $letters, array $cancels, ReconcileWindow $window): array
    {
        $cancelled = array_fill_keys(array_map(static fn (array $c): string => (string) $c['message']->id, $cancels), true);
        $kept = static fn (string $why): array => [null, ['contact' => null, 'step' => null, 'action' => 'stage_kept:'.$why]];
        $remaining = $letters->reject(fn (Message $m): bool => isset($cancelled[$m->id]));

        return match (true) {
            $refusal !== null => $kept($refusal),
            ! in_array($company->stage, [Stage::SENT, Stage::AWAITING_APPROVAL], true) => $kept($company->stage),
            $letters->contains(fn (Message $m): bool => $window->wentOut($m)) => $kept('letter_went_out'),
            $remaining->contains(fn (Message $m): bool => in_array($m->status, [...self::OPEN, Message::SENDING], true)) => $kept('open_letters'),
            $remaining->contains(fn (Message $m): bool => ! ($m->status === Message::CANCELLED && in_array($m->last_error, TakenBack::REASONS, true))) => [LeadPlan::RESET_PERSON_DRAFTS, null],
            default => [LeadPlan::RESET, null],
        };
    }

    /** @param  Collection<int, Message>  $letters */
    private static function live(Collection $letters, string $seriesId, int $step): ?Message
    {
        return $letters->filter(fn (Message $m): bool => $m->series_id === $seriesId && $m->sequence_step === $step)
            ->sortBy(fn (Message $m): array => [$m->status === Message::CANCELLED ? 1 : 0, -($m->created_at?->getTimestamp() ?? 0)])
            ->first();
    }

    /** @return array{message: Message, contact: Contact, reason: string, action: string} */
    private static function supersede(Message $m, Contact $contact, ?string $refusal): array
    {
        return $refusal === null && $m->status === Message::APPROVED && ! LetterTemplates::hasPortalLink((string) $m->body)
            ? self::cancel($m, $contact, TakenBack::NO_PORTAL_LINK, LeadPlan::NO_PORTAL_LINK)
            : self::cancel($m, $contact, TakenBack::SUPERSEDED, LeadPlan::SUPERSEDED);
    }

    /** @return array{message: Message, contact: Contact, reason: string, action: string} */
    private static function cancel(Message $m, Contact $contact, string $reason, string $action): array
    {
        return ['message' => $m, 'contact' => $contact, 'reason' => $reason, 'action' => $action];
    }

    /** "Re: <subject>" for the thread, or null when it would be too long. */
    private static function replySubject(string $subject): ?string
    {
        $subject = trim($subject);
        $reply = preg_match('/^re:/iu', $subject) === 1 ? $subject : 'Re: '.$subject;

        return $subject !== '' && mb_strlen($reply) <= SeriesService::SUBJECT_MAX ? $reply : null;
    }
}
