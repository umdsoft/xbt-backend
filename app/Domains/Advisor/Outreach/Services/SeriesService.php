<?php

declare(strict_types=1);

namespace App\Domains\Advisor\Outreach\Services;

use App\Domains\Advisor\Outreach\Support\BlockedCountries;
use App\Domains\Advisor\Outreach\Support\LetterTiers;
use App\Domains\Advisor\Outreach\Models\Company;
use App\Domains\Advisor\Outreach\Models\Contact;
use App\Domains\Advisor\Outreach\Models\Message;
use App\Domains\Advisor\Outreach\Models\Reply;
use App\Domains\Advisor\Outreach\Models\Suppression;
use App\Domains\Advisor\Outreach\Support\Actor;
use App\Domains\Advisor\Outreach\Support\RuleViolation;
use App\Domains\Advisor\Outreach\Support\Stage;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Letter series as drafts (SPEC §4.3 create_draft, PLAN-send.md §6).
 *
 * A series is 1–3 letters to one contact (days 0 / 4 / 10 after the first
 * letter actually leaves — the send scheduler computes the dates, nothing is
 * scheduled here). Everything this class writes is a DRAFT: it never approves
 * and never sends. Approval stays a human action in the UI.
 *
 * Revising goes through ApprovalService::edit, but only for draft/rejected
 * letters: revising an approved letter would silently drop the approval, so
 * that path is refused here (a person may still do it in the UI).
 */
final class SeriesService
{
    public const MAX_STEPS = 3;

    /** Who wrote a series (spec 2026-09-29 §3). */
    public const DRAFTED_BY = ['local_ai', 'claude', 'person'];

    /** Day offsets of steps 1..3 relative to the first letter (SPEC §4.3). */
    public const STEP_OFFSET_DAYS = [1 => 0, 2 => 4, 3 => 10];

    public const SUBJECT_MAX = 300;

    public const BODY_MAX = 20000;

    /** Statuses that make a series "open": it may still be sent. */
    public const OPEN_STATUSES = [Message::DRAFT, Message::APPROVED, Message::SENDING];

    /** Lead stages in which a series can go out (SendGuard FIRST_LETTER/FOLLOW_UP + verified). */
    public const DRAFTABLE_STAGES = [Stage::VERIFIED, Stage::AWAITING_APPROVAL, Stage::SENT];

    private const REVISABLE = [Message::DRAFT, Message::REJECTED];

    public function __construct(
        private readonly OutreachGate $gate,
        private readonly StageMachine $stages,
        private readonly ApprovalService $approvals,
        private readonly AuditLogger $audit,
    ) {}

    /** @return array<string, mixed> */
    public static function rules(): array
    {
        return [
            'contact_id' => ['required', 'uuid'],
            'language' => ['required', 'string', 'regex:/^[a-z]{2}$/'],
            'steps' => ['required', 'array', 'min:1', 'max:'.self::MAX_STEPS],
            'steps.*.subject' => ['required', 'string', 'min:3', 'max:'.self::SUBJECT_MAX],
            'steps.*.body' => ['required', 'string', 'min:20', 'max:'.self::BODY_MAX],
        ];
    }

    /** @return array<string, mixed> */
    public static function reviseRules(): array
    {
        return [
            'message_id' => ['required', 'uuid'],
            'subject' => ['required_without:body', 'nullable', 'string', 'min:3', 'max:'.self::SUBJECT_MAX],
            'body' => ['required_without:subject', 'nullable', 'string', 'min:20', 'max:'.self::BODY_MAX],
        ];
    }

    /**
     * @param  array<string, mixed>  $data  already shape-validated
     * @param  ?string  $draftedBy  local_ai | claude | person; null = derived from the channel
     * @return array{series_id: string, messages: Collection<int, Message>, stage_moved: bool, company: Company}
     */
    public function create(Actor $actor, array $data, ?string $draftedBy = null): array
    {
        $this->gate->require($actor, OutreachGate::MANAGE);

        $draftedBy ??= match ($actor->via) {
            Stage::VIA_MCP => 'claude',
            Stage::VIA_UI => 'person',
            default => 'local_ai',
        };
        if (! in_array($draftedBy, self::DRAFTED_BY, true)) {
            throw new \InvalidArgumentException("Unknown drafted_by: {$draftedBy}");
        }

        return DB::connection('advisor')->transaction(function () use ($actor, $data, $draftedBy): array {
            $contact = $this->accessibleContact($actor, (string) $data['contact_id'], $company);
            $language = (string) $data['language'];

            $this->assertDraftable($company, $contact, $language);
            $this->assertNoOpenSeries($contact);

            $seriesId = (string) Str::uuid();
            $messages = new Collection;
            foreach (array_values($data['steps']) as $i => $step) {
                $message = new Message([
                    'contact_id' => $contact->id,
                    'series_id' => $seriesId,
                    'sequence_step' => $i + 1,
                    'language' => $language,
                    'subject' => trim((string) $step['subject']),
                    'body' => (string) $step['body'],
                    'status' => Message::DRAFT,
                ]);
                $message->forceFill(['created_by' => $actor->userId(), 'drafted_by' => $draftedBy])->save();
                $messages->push($message);
            }

            $this->audit->log($actor, 'series.drafted', 'company', $company->id, [
                'series_id' => $seriesId,
                'contact_id' => $contact->id,
                'language' => $language,
                'message_ids' => $messages->pluck('id')->all(),
                'drafted_by' => $draftedBy,
            ]);

            $moved = $company->stage === Stage::VERIFIED;
            if ($moved) {
                // Documented choice: the first series puts the lead into the approval queue.
                $this->stages->apply($actor, $company, Stage::AWAITING_APPROVAL, 'series_drafted');
            }

            return ['series_id' => $seriesId, 'messages' => $messages, 'stage_moved' => $moved, 'company' => $company];
        });
    }

    /**
     * One follow-up DRAFT that continues `$previous`'s series with the next step, after `$previous` really went out
     * (outreach:reconcile-undelivered, 2026-10-09: the letter that should have followed it never left the mail server).
     * It joins the same series so it threads under the delivered letter; the cancelled copy of that step stays there as
     * history. Never approved here, never sent here: a person approves it in the UI and SendGuard checks it again.
     *
     * Refused (RuleViolation NOT_DRAFTABLE, nothing written) when a series could not be drafted for the lead at all
     * (assertDraftable), and also when its sanctions are not checked clear, it is not in `sent`, the contact replied,
     * `$previous` did not go out or was the last step; ALREADY_OPEN while the contact has a letter not sent yet.
     *
     * @param  array{subject: string, body: string}  $letter
     * @param  ?Carbon  $scheduledFor  the cadence date; null = due as soon as a person approves it
     */
    public function draftFollowUp(Actor $actor, Message $previous, array $letter, ?Carbon $scheduledFor, string $reason): Message
    {
        $this->gate->require($actor, OutreachGate::MANAGE);
        $subject = trim((string) ($letter['subject'] ?? ''));
        $body = (string) ($letter['body'] ?? '');
        if (mb_strlen($subject) < 3 || mb_strlen($subject) > self::SUBJECT_MAX || mb_strlen($body) < 20 || mb_strlen($body) > self::BODY_MAX) {
            throw new RuleViolation(RuleViolation::INVALID_INPUT, 'Хат мавзуси ёки матни узунлиги нотўғри.');
        }

        return DB::connection('advisor')->transaction(function () use ($actor, $previous, $subject, $body, $scheduledFor, $reason): Message {
            $contact = $this->accessibleContact($actor, (string) $previous->contact_id, $company);
            $previous = Message::query()->lockForUpdate()->findOrFail($previous->id);
            $language = (string) $previous->language;

            $this->assertDraftable($company, $contact, $language);
            $this->assertFollowUpDraftable($company, $contact, $previous);
            $this->assertNoOpenSeries($contact);

            $message = new Message([
                'contact_id' => $contact->id,
                'series_id' => $previous->series_id,
                'sequence_step' => $previous->sequence_step + 1,
                'language' => $language,
                'subject' => $subject,
                'body' => $body,
                'status' => Message::DRAFT,
                'scheduled_for' => $scheduledFor,
            ]);
            $message->forceFill(['created_by' => $actor->userId(), 'drafted_by' => 'local_ai'])->save();

            $this->audit->log($actor, 'series.follow_up_drafted', 'company', $company->id, [
                'series_id' => $previous->series_id,
                'contact_id' => $contact->id,
                'message_id' => $message->id,
                'step' => $message->sequence_step,
                'scheduled_for' => $scheduledFor?->toIso8601String(),
                'reason' => $reason,
            ]);

            return $message;
        });
    }

    /**
     * Revise a draft or rejected letter. Rejected letters return to draft
     * (ApprovalService::edit). Approved, sending and final letters are refused.
     *
     * @param  array{subject?: ?string, body?: ?string}  $data
     */
    public function revise(Actor $actor, string $messageId, array $data): Message
    {
        $this->gate->require($actor, OutreachGate::MANAGE);

        return DB::connection('advisor')->transaction(function () use ($actor, $messageId, $data): Message {
            // Lock first so a person cannot approve between this check and the edit.
            $message = $this->lockMessage($actor, $messageId);

            if ($message->isReplyLetter()) {
                // Its own rules (no signature, no new link, "Re:" subject) live in draft_reply_letter.
                throw new RuleViolation(RuleViolation::NOT_EDITABLE, 'Жавоб хати draft_reply_letter орқали қайта ёзилади.', ['check' => 'reply_letter']);
            }

            if (! in_array($message->status, self::REVISABLE, true)) {
                throw new RuleViolation(
                    RuleViolation::NOT_EDITABLE,
                    $message->status === Message::APPROVED
                        ? 'Тасдиқланган хат бу канал орқали таҳрирланмайди (тасдиқ бекор бўлиб қолади).'
                        : 'Бу ҳолатдаги хат таҳрирланмайди.',
                    ['status' => $message->status, 'editable_statuses' => self::REVISABLE],
                );
            }

            return $this->approvals->edit(
                $actor,
                $message->id,
                isset($data['subject']) ? trim((string) $data['subject']) : (string) $message->subject,
                isset($data['body']) ? (string) $data['body'] : (string) $message->body,
            );
        });
    }

    /**
     * Stops every series of a lead: its letters not sent yet (draft, approved, scheduled follow-ups included) are
     * cancelled, audited once as messages.cancelled with the reason. A letter a send worker already claimed
     * (sending) is left to it; SendGuard decides at send time. The one cancel path of a lead's series, used when
     * the lead declines (ReplyService) and when its country is blocked (BlockedCountriesArchive). Call inside the
     * caller's transaction, with the lead locked.
     *
     * @return int letters cancelled
     */
    public function stopAll(Actor $actor, Company $company, string $reason): int
    {
        $cancelled = Message::query()
            ->whereIn('contact_id', $company->contacts()->select('id'))
            ->whereIn('status', [Message::DRAFT, Message::APPROVED])
            ->update(['status' => Message::CANCELLED]);
        if ($cancelled > 0) {
            $this->audit->log($actor, 'messages.cancelled', 'company', $company->id, ['count' => $cancelled, 'reason' => $reason]);
        }

        return $cancelled;
    }

    /** Resolve a contact of a lead the actor may access; locks the lead. */
    private function accessibleContact(Actor $actor, string $contactId, ?Company &$company): Contact
    {
        $found = Str::isUuid($contactId) ? Contact::query()->find($contactId) : null;
        if ($found === null) {
            throw new RuleViolation(RuleViolation::NOT_FOUND, 'Контакт топилмади.');
        }

        try {
            $company = $this->gate->company($actor, $found->company_id, lock: true);
        } catch (RuleViolation) {
            throw new RuleViolation(RuleViolation::NOT_FOUND, 'Контакт топилмади.');
        }

        return Contact::query()->findOrFail($found->id);
    }

    private function assertDraftable(Company $company, Contact $contact, string $language): void
    {
        $allowed = $this->allowedLanguages($company, $contact);

        $problem = match (true) {
            ! $contact->isActive() => ['contact_inactive', 'Контакт фаол эмас (боғланилмасин/обунадан чиққан/email нотўғри).'],
            $contact->email === null || $contact->email === '' => ['no_email', 'Контактнинг email манзили йўқ.'],
            $this->isSuppressed((string) $contact->email) => ['suppressed', 'Бу манзил юборилмайдиганлар рўйхатида.'],
            $company->sanctions_status === 'hit' || $company->stage === Stage::BLOCKED_SANCTIONS => ['sanctions_hit', 'Компания санкция рўйхатида.'],
            Stage::isClosed($company->stage) => ['lead_closed', 'Лид ёпилган.'],
            ! in_array($company->stage, self::DRAFTABLE_STAGES, true) => ['stage_not_ready', 'Лид бу босқичда хат қабул қилмайди.'],
            ! LetterTiers::allows($company->tier) => ['low_tier', LetterTiers::refusal()],
            $company->country === null || $company->country->excluded => ['country_excluded', 'Давлат истисно қилинган.'],
            BlockedCountries::blocks($company->country_code) => [BlockedCountries::REASON, BlockedCountries::refusal($company->country_code)],
            ! in_array($language, $allowed, true) => ['language_mismatch', 'Хат тили контакт ёки компания тилига мос эмас.'],
            default => null,
        };

        if ($problem !== null) {
            throw new RuleViolation(RuleViolation::NOT_DRAFTABLE, $problem[1], [
                'check' => $problem[0],
                'stage' => $company->stage,
                'allowed_stages' => self::DRAFTABLE_STAGES,
                'allowed_languages' => $allowed,
            ]);
        }
    }

    /** What a follow-up needs on top of assertDraftable: the series' earlier letter went out and nobody answered. */
    private function assertFollowUpDraftable(Company $company, Contact $contact, Message $previous): void
    {
        $problem = match (true) {
            // Owner decision 2026-09-27: only companies checked as clear are mailed.
            $company->sanctions_status !== 'clear' => ['sanctions_unchecked', 'Компания санкция бўйича «Тоза» деб текширилмаган.'],
            $company->stage !== Stage::SENT => ['stage_not_ready', 'Давомий хат фақат «Юборилди» босқичидаги лидга ёзилади.'],
            $this->contactReplied($contact) => ['contact_replied', 'Контакт жавоб берган — давомий хат ёзилмайди.'],
            $previous->series_id === null || $previous->status !== Message::SENT => ['previous_not_sent', 'Олдинги хат юборилмаган.'],
            $previous->sequence_step >= self::MAX_STEPS => ['series_complete', 'Серия тугаган.'],
            default => null,
        };

        if ($problem !== null) {
            throw new RuleViolation(RuleViolation::NOT_DRAFTABLE, $problem[1], ['check' => $problem[0], 'stage' => $company->stage]);
        }
    }

    /** Any letter of the contact answered, or any incoming mail from it except an auto-reply. */
    private function contactReplied(Contact $contact): bool
    {
        $letters = Message::query()->where('contact_id', $contact->id);

        // Only a person's reply counts: auto-replies and mail-server notices (bounce, "Delayed Mail") do not.
        return (clone $letters)->where('status', Message::REPLIED)->exists()
            || Reply::query()->where('kind', 'reply')
                ->where(fn ($q) => $q->where('contact_id', $contact->id)->orWhereIn('message_id', (clone $letters)->select('id')))
                ->exists();
    }

    private function assertNoOpenSeries(Contact $contact): void
    {
        $open = Message::query()
            ->where('contact_id', $contact->id)
            ->whereIn('status', self::OPEN_STATUSES)
            ->orderBy('created_at')
            ->first();

        if ($open !== null) {
            throw new RuleViolation(
                RuleViolation::ALREADY_OPEN,
                'Бу контакт учун очиқ хат серияси бор — янгисини эмас, мавжудини таҳрирланг.',
                ['series_id' => $open->series_id, 'message_id' => $open->id, 'status' => $open->status],
            );
        }
    }

    /**
     * Contact language, country language, company working languages, English.
     *
     * @return array<int, string>
     */
    private function allowedLanguages(Company $company, Contact $contact): array
    {
        return array_values(array_unique(array_filter([
            $contact->language,
            $company->country?->default_language,
            ...($company->languages ?? []),
            'en',
        ], static fn ($l): bool => is_string($l) && $l !== '')));
    }

    private function isSuppressed(string $email): bool
    {
        $email = strtolower($email);
        $domain = substr((string) strrchr($email, '@'), 1);

        return Suppression::query()
            ->where('email', $email)
            ->when($domain !== '', fn ($q) => $q->orWhere('domain', $domain))
            ->exists();
    }

    private function lockMessage(Actor $actor, string $id): Message
    {
        $companies = $this->gate->scope(Company::query(), $actor)->select('id');

        $message = Str::isUuid($id)
            ? Message::query()
                ->whereIn('contact_id', Contact::query()->whereIn('company_id', $companies)->select('id'))
                ->lockForUpdate()->find($id)
            : null;

        return $message ?? throw new RuleViolation(RuleViolation::NOT_FOUND, 'Хат топилмади.');
    }
}
