<?php

declare(strict_types=1);

namespace App\Domains\Advisor\Outreach\Services\ReplyLetters;

use App\Domains\Advisor\Outreach\Models\Company;
use App\Domains\Advisor\Outreach\Models\Contact;
use App\Domains\Advisor\Outreach\Models\Message;
use App\Domains\Advisor\Outreach\Models\Reply;
use App\Domains\Advisor\Outreach\Models\SendLogEntry;
use App\Domains\Advisor\Outreach\Services\AuditLogger;
use App\Domains\Advisor\Outreach\Services\OutreachGate;
use App\Domains\Advisor\Outreach\Services\ReplyService;
use App\Domains\Advisor\Outreach\Services\Sending\GuardDecision;
use App\Domains\Advisor\Outreach\Services\Sending\LetterSender;
use App\Domains\Advisor\Outreach\Services\Sending\SendDispatcher;
use App\Domains\Advisor\Outreach\Support\Actor;
use App\Domains\Advisor\Outreach\Support\RuleViolation;
use App\Domains\Advisor\Outreach\Support\Stage;
use Illuminate\Support\Facades\DB;

/**
 * Reply letters («Жавоб хатлари», owner design 2026-10-13): a personal answer to a person's reply, drafted by Claude
 * (MCP draft_reply_letter), reviewed and edited by a person, sent on approval inside the email thread.
 *
 *   draft    one live answer per reply; a new draft replaces the old text in place (the old text goes to the audit).
 *            Refused for a reply that must not be answered (ReplyLetterRules::refusal), an answer already approved or
 *            sent, and text with a signature, placeholder or new link.
 *   approve  UI only, `outreach.approve`: the person's edits are saved and audited, the text they saw is approved,
 *            then SendDispatcher::sendReplyLetter sends it at once (outside the cold caps, inside every hard guard).
 *            If sending is paused, off or the SMTP retries, the letter stays approved and goes later.
 *   cancel   a person drops the draft (or an approved answer still waiting); the reply needs an answer again.
 *
 * Every write is audited; nothing here sends without a person's approval (CLAUDE.md rule 1).
 */
final class ReplyLetterService
{
    /** Statuses in which an answer occupies its reply and cannot be replaced by a new draft. */
    private const LOCKED = [Message::APPROVED, Message::SENDING, Message::SENT, Message::REPLIED, Message::BOUNCED, Message::SEND_UNKNOWN];

    public function __construct(
        private readonly OutreachGate $gate,
        private readonly ReplyService $replies,
        private readonly AuditLogger $audit,
        private readonly SendDispatcher $dispatcher,
    ) {}

    /** @return array<string, mixed> */
    public static function draftRules(): array
    {
        return [
            'reply_id' => ['required', 'uuid'],
            'subject' => ['nullable', 'string', 'max:'.ReplyLetterRules::SUBJECT_MAX],
            'body' => ['required', 'string', 'max:'.ReplyLetterRules::BODY_MAX],
            'language' => ['nullable', 'string', 'regex:/^[a-z]{2}$/'],
        ];
    }

    /** @return array<string, mixed> */
    public static function approveRules(): array
    {
        return [
            'subject' => ['required', 'string', 'max:'.ReplyLetterRules::SUBJECT_MAX],
            'body' => ['required', 'string', 'max:'.ReplyLetterRules::BODY_MAX],
            'body_hash' => ['required', 'string', 'size:64'],
        ];
    }

    /** @param  array{reply_id: string, subject?: ?string, body: string, language?: ?string}  $data */
    public function draft(Actor $actor, array $data): Message
    {
        $this->gate->require($actor, OutreachGate::MANAGE);

        return $this->saveDraft($actor, $data, byPerson: false);
    }

    /** @return array<string, mixed> */
    public static function writeRules(): array
    {
        return [
            'subject' => ['nullable', 'string', 'max:'.ReplyLetterRules::SUBJECT_MAX],
            'body' => ['required', 'string', 'max:'.ReplyLetterRules::BODY_MAX],
            'send' => ['nullable', 'boolean'],
        ];
    }

    /**
     * A person writes the answer by hand in «Жавоблар» (owner request 2026-10-17): UI only, `outreach.approve`, on a
     * lead they may act on. Creates or replaces the draft as the person's (Claude never overwrites it); with $send it
     * is approved and sent at once, exactly as approveAndSend (a second click finds it approved or sent and is refused).
     *
     * @return array{letter: Message, outcome: array{status: string, reason: ?string}|null}
     */
    public function write(Actor $actor, string $replyId, ?string $subject, string $body, bool $send): array
    {
        $this->requireApprover($actor);
        $letter = $this->saveDraft($actor, ['reply_id' => $replyId, 'subject' => $subject, 'body' => $body], byPerson: true);
        if (! $send) {
            return ['letter' => $letter, 'outcome' => null];
        }

        return $this->approveAndSend($actor, $replyId, (string) $letter->subject, (string) $letter->body, (string) $letter->body_hash);
    }

    /** @param  array{reply_id: string, subject?: ?string, body: string, language?: ?string}  $data */
    private function saveDraft(Actor $actor, array $data, bool $byPerson): Message
    {
        return DB::connection('advisor')->transaction(function () use ($actor, $data, $byPerson): Message {
            [$reply, $contact, $company] = $this->lockReply($actor, (string) $data['reply_id']);
            $this->assertAnswerable($reply, $contact, $company, RuleViolation::NOT_DRAFTABLE);

            $current = $this->liveAnswer($reply, lock: true);
            if ($current !== null && in_array($current->status, self::LOCKED, true)) {
                throw new RuleViolation(RuleViolation::NOT_DRAFTABLE, 'Бу жавобга хат аллақачон тасдиқланган ёки юборилган.', [
                    'check' => 'already_answered', 'message_id' => $current->id, 'status' => $current->status,
                ]);
            }
            if ($current !== null && ! $byPerson && $current->drafted_by === 'person') {
                // A person's own text is theirs: Claude drafts again only after they cancel it.
                throw new RuleViolation(RuleViolation::NOT_DRAFTABLE, 'Бу жавобга хатни инсон ёзган — уни Claude алмаштирмайди.', [
                    'check' => 'person_draft', 'message_id' => $current->id,
                ]);
            }

            $anchor = $reply->message_id === null ? null : Message::query()->find($reply->message_id);
            $subject = ReplyLetterRules::subject($data['subject'] ?? null, $reply, $anchor);
            $body = $this->normalizeBody((string) $data['body']);
            $this->assertText($subject, $body, $contact, $byPerson);

            return $current === null
                ? $this->createDraft($actor, $reply, $contact, $anchor, $subject, $body, $data['language'] ?? null)
                : $this->replaceDraft($actor, $current, $subject, $body);
        });
    }

    /**
     * Approve the text the person saw (and maybe edited) and send it now.
     *
     * @return array{letter: Message, outcome: array{status: string, reason: ?string}}
     */
    public function approveAndSend(Actor $actor, string $replyId, string $subject, string $body, string $seenHash): array
    {
        $this->requireApprover($actor);

        $letter = DB::connection('advisor')->transaction(function () use ($actor, $replyId, $subject, $body, $seenHash): Message {
            [$reply, $contact, $company] = $this->lockReply($actor, $replyId);
            $letter = $this->liveAnswer($reply, lock: true);

            $problem = match (true) {
                $letter === null => ['no_draft', 'Бу жавобга хат қораламаси йўқ.'],
                $letter->status !== Message::DRAFT => ['not_draft', 'Фақат қоралама тасдиқланади.'],
                ! hash_equals($letter->currentHash(), $seenHash) => ['text_changed', 'Қоралама ўзгарган (Claude янгилаган бўлиши мумкин) — қайта кўриб чиқинг.'],
                default => null,
            };
            if ($problem !== null) {
                throw new RuleViolation(RuleViolation::NOT_APPROVABLE, $problem[1], ['check' => $problem[0]]);
            }
            $this->assertAnswerable($reply, $contact, $company, RuleViolation::NOT_APPROVABLE);

            $anchor = $reply->message_id === null ? null : Message::query()->find($reply->message_id);
            $subject = ReplyLetterRules::subject($subject, $reply, $anchor);
            $body = $this->normalizeBody($body);
            $this->assertText($subject, $body, $contact, byPerson: true);
            $this->applyEdit($actor, $letter, $subject, $body);

            $letter->forceFill([
                'status' => Message::APPROVED,
                'approved_by_user_id' => $actor->userId(),
                'approved_at' => now(),
                'scheduled_for' => null,
            ])->save();
            $this->audit->log($actor, 'message.approved', 'message', $letter->id, [
                'body_hash' => $letter->body_hash, 'letter_kind' => Message::KIND_REPLY, 'reply_id' => $reply->id,
            ]);

            return $letter;
        });

        $result = $this->dispatcher->sendReplyLetter($letter, now());

        return ['letter' => $letter->fresh() ?? $letter, 'outcome' => self::outcome($result, $letter)];
    }

    public function cancel(Actor $actor, string $replyId): Message
    {
        if ($actor->via !== Stage::VIA_UI) {
            throw new RuleViolation(RuleViolation::FORBIDDEN, 'Жавоб хатини фақат инсон интерфейс орқали бекор қилади.');
        }
        $this->gate->require($actor, OutreachGate::MANAGE);

        return DB::connection('advisor')->transaction(function () use ($actor, $replyId): Message {
            [$reply] = $this->lockReply($actor, $replyId);
            $letter = $this->liveAnswer($reply, lock: true);
            if ($letter === null || ! in_array($letter->status, [Message::DRAFT, Message::APPROVED], true)) {
                throw new RuleViolation(RuleViolation::IRREVERSIBLE, 'Бекор қиладиган жавоб хати йўқ (юборилган хат бекор қилинмайди).', ['status' => $letter?->status]);
            }
            if ($letter->status === Message::APPROVED) {
                $this->gate->require($actor, OutreachGate::APPROVE);   // undoing an approval is an approver's call
            }

            $from = $letter->status;
            $letter->forceFill(['status' => Message::CANCELLED, 'last_error' => 'reply_letter_cancelled'])->save();
            $this->audit->log($actor, 'message.cancelled', 'message', $letter->id, [
                'reason' => 'reply_letter_cancelled', 'from_status' => $from, 'reply_id' => $reply->id,
            ]);

            return $letter;
        });
    }

    /**
     * What sendReplyLetter's result means for the person who approved.
     *
     * @return array{status: string, reason: ?string}
     */
    private static function outcome(string $result, Message $letter): array
    {
        $reason = $letter->fresh()?->last_error;

        return match ($result) {
            LetterSender::SENT => ['status' => 'sent', 'reason' => null],
            SendDispatcher::MODE_OFF => ['status' => 'queued', 'reason' => 'mode_off'],
            LetterSender::DEFERRED => ['status' => 'queued', 'reason' => 'smtp_retry'],
            'no_sender', 'claimed_elsewhere' => ['status' => 'queued', 'reason' => $result],
            GuardDecision::HOLD => ['status' => 'queued', 'reason' => self::holdReason($letter)],
            GuardDecision::CANCEL => ['status' => 'cancelled', 'reason' => $reason],
            GuardDecision::REVERT => ['status' => 'reverted', 'reason' => $reason],
            LetterSender::FAILED => ['status' => 'failed', 'reason' => $reason],
            LetterSender::UNKNOWN => ['status' => 'unknown', 'reason' => $reason],
            default => ['status' => 'queued', 'reason' => $result],
        };
    }

    private static function holdReason(Message $letter): ?string
    {
        return SendLogEntry::query()->where('message_id', $letter->id)
            ->where('outcome', 'held')->orderByDesc('created_at')->value('reason');
    }

    private function createDraft(Actor $actor, Reply $reply, Contact $contact, ?Message $anchor, string $subject, string $body, ?string $language): Message
    {
        $letter = new Message([
            'contact_id' => $contact->id,
            'reply_id' => $reply->id,
            'letter_kind' => Message::KIND_REPLY,
            'sequence_step' => 0,
            'language' => $language ?? $anchor?->language ?? $contact->language ?? 'en',
            'subject' => $subject,
            'body' => $body,
            'status' => Message::DRAFT,
        ]);
        $letter->forceFill(['created_by' => $actor->userId(), 'drafted_by' => self::draftedBy($actor)])->save();

        $this->audit->log($actor, 'reply_letter.drafted', 'message', $letter->id, [
            'reply_id' => $reply->id, 'contact_id' => $contact->id, 'body_hash' => $letter->body_hash, 'drafted_by' => $letter->drafted_by,
        ]);

        return $letter;
    }

    private function replaceDraft(Actor $actor, Message $letter, string $subject, string $body): Message
    {
        $previous = ['subject' => $letter->subject, 'body' => $letter->body, 'hash' => $letter->body_hash, 'drafted_by' => $letter->drafted_by];
        $letter->fill(['subject' => $subject, 'body' => $body]);
        $letter->forceFill(['drafted_by' => self::draftedBy($actor)])->save();

        $this->audit->log($actor, 'reply_letter.redrafted', 'message', $letter->id, [
            'reply_id' => $letter->reply_id,
            'body_hash' => $letter->body_hash,
            'previous_hash' => $previous['hash'],
            'previous_subject' => $previous['subject'],
            'previous_body' => $previous['body'],
            'previous_drafted_by' => $previous['drafted_by'],
        ]);

        return $letter;
    }

    /** The person changed Claude's text before approving: saved and audited with the text it replaced. */
    private function applyEdit(Actor $actor, Message $letter, string $subject, string $body): void
    {
        $previous = ['subject' => $letter->subject, 'body' => $letter->body, 'hash' => $letter->body_hash];
        $letter->fill(['subject' => $subject, 'body' => $body]);
        if (! $letter->isDirty(['subject', 'body'])) {
            return;
        }
        $letter->save();

        $this->audit->log($actor, 'message.edited', 'message', $letter->id, [
            'from_status' => Message::DRAFT,
            'to_status' => Message::DRAFT,
            'body_hash' => $letter->body_hash,
            'previous_hash' => $previous['hash'],
            'previous_subject' => $previous['subject'],
            'previous_body' => $previous['body'],
            'letter_kind' => Message::KIND_REPLY,
        ]);
    }

    /** @return array{0: Reply, 1: ?Contact, 2: ?Company} the reply (locked) and the lead it belongs to */
    private function lockReply(Actor $actor, string $replyId): array
    {
        $reply = $this->replies->find($actor, $replyId, lock: true, forWrite: true);
        $links = $this->replies->links($reply);
        $company = $links['company_id'] === null ? null : Company::query()->with('country')->find($links['company_id']);
        $contact = $links['contact_id'] === null ? null : Contact::query()->find($links['contact_id']);
        if ($contact !== null && $company !== null && $contact->company_id !== $company->id) {
            $contact = null;   // a link that does not fit the lead is no recipient
        }

        // Belt and braces: writing needs ownership (or all-leads rights), never only the read-only thread view.
        if ($company !== null && ! $this->gate->canAccess($actor, $company)) {
            throw new RuleViolation(RuleViolation::NOT_FOUND, 'Хат топилмади.');
        }

        return [$reply, $contact, $company];
    }

    private function liveAnswer(Reply $reply, bool $lock = false): ?Message
    {
        $query = Message::query()->replyLetters()->where('reply_id', $reply->id)->whereNotIn('status', Message::RELEASED);

        return ($lock ? $query->lockForUpdate() : $query)->first();
    }

    private function assertAnswerable(Reply $reply, ?Contact $contact, ?Company $company, string $reason): void
    {
        $problem = ReplyLetterRules::refusal($reply, $contact, $company);
        if ($problem === null && $reply->handled_at !== null && $this->liveAnswer($reply) === null) {
            $problem = ['reply_handled', 'Бу жавоб «кўриб чиқилди» деб белгиланган — унга хат ёзилмайди.'];
        }
        if ($problem !== null) {
            throw new RuleViolation($reason, $problem[1], ['check' => $problem[0]]);
        }
    }

    /** $byPerson: the approver's own text may carry any link (e.g. a meeting they set up); Claude's may not. */
    private function assertText(string $subject, string $body, Contact $contact, bool $byPerson = false): void
    {
        $allowed = $byPerson ? null : ReplyLetterRules::allowedUrls($contact);
        $problems = ReplyLetterRules::textProblems($subject, $body, $allowed);
        if ($problems !== []) {
            throw new RuleViolation(RuleViolation::INVALID_INPUT, 'Хат матни қоидаларга мос эмас: '.implode(', ', $problems).'.', ['problems' => $problems]);
        }
    }

    private function normalizeBody(string $body): string
    {
        return rtrim(str_replace(["\r\n", "\r"], "\n", $body));
    }

    private function requireApprover(Actor $actor): void
    {
        if ($actor->via !== Stage::VIA_UI) {
            throw new RuleViolation(RuleViolation::FORBIDDEN, 'Хатни фақат инсон интерфейс орқали тасдиқлайди.');
        }
        $this->gate->require($actor, OutreachGate::APPROVE);
    }

    private static function draftedBy(Actor $actor): string
    {
        return $actor->via === Stage::VIA_MCP ? 'claude' : 'person';
    }
}
