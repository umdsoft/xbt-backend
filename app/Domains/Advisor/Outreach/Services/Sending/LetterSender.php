<?php

declare(strict_types=1);

namespace App\Domains\Advisor\Outreach\Services\Sending;

use App\Domains\Advisor\Outreach\Models\Message;
use App\Domains\Advisor\Outreach\Models\Reply;
use App\Domains\Advisor\Outreach\Models\Sender;
use App\Domains\Advisor\Outreach\Models\SendLogEntry;
use App\Domains\Advisor\Outreach\Services\AuditLogger;
use App\Domains\Advisor\Outreach\Services\ReplyLetters\ReplyThreading;
use App\Domains\Advisor\Outreach\Services\StageMachine;
use App\Domains\Advisor\Outreach\Support\Actor;
use App\Domains\Advisor\Outreach\Support\Stage;
use Illuminate\Mail\Message as MailMessage;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\HtmlString;
use Illuminate\Support\Str;
use Symfony\Component\Mailer\Exception\TransportExceptionInterface;
use Throwable;

/**
 * Puts one claimed letter on the wire through the `outreach` mailer (Mailcow)
 * and records the outcome (PLAN-send.md §3, §5, §7). The letter is
 * multipart/alternative: plain text + the designed HTML part (LetterComposer).
 *
 * Failure handling is deliberately conservative:
 *   4xx / could not connect  -> back to the queue, retried later (server refused, nothing left)
 *   template did not render  -> same as 4xx (nothing was sent)
 *   5xx                      -> failed (and the mailbox paused if it looks like a block)
 *   anything else            -> send_unknown: may have been delivered, a person decides
 */
final class LetterSender
{
    /** Breaker reason for our own SMTP failing repeatedly; the dispatcher retries it after a cool-down. */
    public const SMTP_BREAKER_REASON = 'consecutive_smtp_failures';

    public const SENT = 'sent';

    public const DEFERRED = 'deferred';

    public const FAILED = 'failed';

    public const UNKNOWN = 'unknown';

    private const BLOCK_MARKERS = ['block', 'spam', 'blacklist', 'listed', 'reputation', 'policy', 'rejected due to'];

    public function __construct(
        private readonly AuditLogger $audit,
        private readonly StageMachine $stages,
        private readonly SendControl $control,
        private readonly LetterComposer $letters,
        private readonly SentCopy $sentCopy,
    ) {}

    public function deliver(Message $message, Sender $sender, Carbon $now): string
    {
        $contact = $message->contact;
        $domain = substr((string) strrchr($sender->email, '@'), 1);
        $messageId = Str::uuid()->toString().'@'.$domain;

        // Render before anything goes out: a template error must release the
        // claim (retry later, breaker counts it), never leave the letter stuck in `sending`.
        try {
            $unsubscribeUrl = $this->letters->unsubscribeUrl($message);
            $bodies = [
                'html' => new HtmlString($this->letters->html($message, $sender->email)),
                'raw' => $this->letters->text($message, $sender->email),
            ];
        } catch (Throwable $e) {
            report($e);

            return $this->onRenderFailure($message, $sender, $e, $now);
        }

        $message->forceFill(['message_id_header' => $messageId])->save();

        try {
            // multipart/alternative: the plain-text letter + the designed HTML part.
            $sent = Mail::mailer('outreach')->send($bodies, [], function (MailMessage $mail) use ($message, $sender, $contact, $messageId, $unsubscribeUrl): void {
                $this->compose($mail, $message, $sender, (string) $contact->email, $messageId, $unsubscribeUrl);
            });
        } catch (TransportExceptionInterface $e) {
            return $this->onFailure($message, $sender, $e, $now);
        }

        $this->onSent($message, $sender, $messageId, $now);
        if ($sent !== null) {
            $this->sentCopy->store($sent->toString());   // best effort, after the send is recorded
        }

        return self::SENT;
    }

    private function compose(MailMessage $mail, Message $message, Sender $sender, string $email, string $messageId, string $unsubscribeUrl): void
    {
        $test = config('outreach.send.mode') === 'test';
        // The person (OUTREACH_SENDER_NAME) or else the organization; the pool
        // row's display_name is only a label in the sending dashboard.
        $name = SenderIdentity::fromName();

        $mail->from($sender->email, $name)
            ->replyTo($sender->email, $name)
            ->to($test ? (string) config('outreach.send.test_recipient') : $email)
            ->subject((string) $message->subject);

        if ($bounce = config('outreach.send.bounce_address')) {
            $mail->returnPath((string) $bounce);
        }

        $headers = $mail->getSymfonyMessage()->getHeaders();
        $headers->addIdHeader('Message-ID', $messageId);
        // RFC 8058 one-click unsubscribe (required by Gmail/Yahoo for bulk senders).
        $headers->addTextHeader('List-Unsubscribe', '<'.$unsubscribeUrl.'>');
        $headers->addTextHeader('List-Unsubscribe-Post', 'List-Unsubscribe=One-Click');

        $thread = $this->thread($message);
        if ($thread !== null) {
            $headers->addIdHeader('In-Reply-To', $thread['in_reply_to']);
            $headers->addIdHeader('References', $thread['references']);
        }

        if ($test) {
            $headers->addTextHeader('X-Outreach-Original-To', $email);
        }
    }

    /**
     * Follow-ups continue the thread of the first letter; a reply letter answers the reply it was written for.
     *
     * @return array{in_reply_to: string, references: array<int, string>|string}|null
     */
    private function thread(Message $message): ?array
    {
        if ($message->isReplyLetter()) {
            return ReplyThreading::headers($message);
        }
        if ($message->sequence_step <= 1 || $message->series_id === null) {
            return null;
        }

        $first = Message::query()->where('series_id', $message->series_id)
            ->where('sequence_step', 1)->value('message_id_header');

        return $first === null ? null : ['in_reply_to' => $first, 'references' => $first];
    }

    private function onSent(Message $message, Sender $sender, string $messageId, Carbon $now): void
    {
        DB::connection('advisor')->transaction(function () use ($message, $sender, $messageId, $now): void {
            $message->forceFill([
                'status' => Message::SENT,
                'sent_at' => $now,
                'smtp_message_id' => $messageId,
                'last_error' => null,
            ])->save();

            $this->log($message, $sender, self::SENT, null, null, null);
            $this->audit->log(Actor::system(), 'message.sent', 'message', $message->id, ['sender' => $sender->email, 'step' => $message->sequence_step, 'letter_kind' => $message->letter_kind]);

            // Warm-up counts from the mailbox's first REAL letter (test mode
            // only reaches our own inbox and builds no reputation).
            if (config('outreach.send.mode') === 'live') {
                Sender::startWarmup($sender->id, $now->copy()->setTimezone((string) config('outreach.send.cap_timezone', 'Asia/Tashkent')));
            }

            if ($message->isReplyLetter()) {
                $this->markAnswered($message, $now);

                return;   // an answer in a conversation: no stage move, no follow-ups
            }

            $company = $message->contact->company()->lockForUpdate()->first();
            if ($company !== null && $company->stage === Stage::AWAITING_APPROVAL) {
                $this->stages->apply(Actor::system(), $company, Stage::SENT, 'first_letter_sent');
            }

            if ($message->sequence_step <= 1 && $message->series_id !== null) {
                $this->scheduleFollowUps($message, $now);
            }
        });
    }

    /** The reply this letter answered is dealt with (ReplyService's "handled"). */
    private function markAnswered(Message $letter, Carbon $now): void
    {
        $reply = Reply::query()->lockForUpdate()->find($letter->reply_id);
        if ($reply !== null && $reply->handled_at === null) {
            $reply->forceFill(['handled_at' => $now])->save();
            $this->audit->log(Actor::system(), 'reply.handled', 'reply', $reply->id, ['answered_by_message' => $letter->id]);
        }
    }

    /** Follow-ups are due N days after the first letter actually went out. */
    private function scheduleFollowUps(Message $first, Carbon $sentAt): void
    {
        foreach ((array) config('outreach.send.follow_up_days', []) as $step => $days) {
            Message::query()->where('series_id', $first->series_id)->where('sequence_step', (int) $step)
                ->whereIn('status', [Message::DRAFT, Message::APPROVED])
                ->update(['scheduled_for' => $sentAt->copy()->addDays((int) $days)->format('Y-m-d H:i:sP')]);
        }
    }

    private function onFailure(Message $message, Sender $sender, TransportExceptionInterface $e, Carbon $now): string
    {
        $code = (int) $e->getCode();
        $detail = Str::limit($e->getMessage(), 1000);
        $attempts = $message->send_attempts + 1;

        $outcome = match (true) {
            $code >= 500 && $code < 600 => self::FAILED,
            ($code >= 400 && $code < 500) || $this->neverConnected($e) => $this->retryOrFail($attempts),
            default => self::UNKNOWN,
        };

        return $this->settle($message, $sender, $outcome, $attempts, 'smtp', $code ?: null, $detail, $now);
    }

    /** Nothing reached the SMTP server: back to the queue like a 4xx. */
    private function onRenderFailure(Message $message, Sender $sender, Throwable $e, Carbon $now): string
    {
        $attempts = $message->send_attempts + 1;

        return $this->settle($message, $sender, $this->retryOrFail($attempts), $attempts, 'render', null,
            Str::limit('Letter could not be rendered: '.$e->getMessage(), 1000), $now);
    }

    private function retryOrFail(int $attempts): string
    {
        return $attempts >= (int) config('outreach.send.max_attempts', 3) ? self::FAILED : self::DEFERRED;
    }

    private function settle(Message $message, Sender $sender, string $outcome, int $attempts, string $reason, ?int $code, string $detail, Carbon $now): string
    {
        $message->forceFill([
            'send_attempts' => $attempts,
            'last_error' => $detail,
            'status' => match ($outcome) {
                self::DEFERRED => Message::APPROVED,
                self::FAILED => Message::FAILED,
                default => Message::SEND_UNKNOWN,
            },
            'scheduled_for' => $outcome === self::DEFERRED ? $now->copy()->addMinutes($attempts * (int) config('outreach.send.retry_minutes', 30)) : $message->scheduled_for,
            'claim_id' => null,
            'sender_id' => $outcome === self::DEFERRED ? null : $sender->id,
        ])->save();

        $this->log($message, $sender, $outcome, $reason, $code ?: null, $detail);
        $this->audit->log(Actor::system(), 'message.send_'.$outcome, 'message', $message->id, ['sender' => $sender->email, 'smtp_code' => $code ?: null]);

        if ((int) $code >= 500 && $this->looksLikeBlock($detail)) {
            $sender->forceFill(['paused_at' => $now, 'paused_reason' => 'Blocked by recipient server: '.Str::limit($detail, 200)])->save();
            $this->audit->log(Actor::system(), 'sender.paused', 'sender', $sender->id, ['smtp_code' => $code]);
        }

        $this->checkBreaker();

        return $outcome;
    }

    private function neverConnected(TransportExceptionInterface $e): bool
    {
        $m = strtolower($e->getMessage());

        return str_contains($m, 'could not be established') || str_contains($m, 'unable to connect') || str_contains($m, 'connection refused');
    }

    private function looksLikeBlock(string $detail): bool
    {
        return Str::contains(strtolower($detail), self::BLOCK_MARKERS);
    }

    /** Too many failures in a row: stop everything until a person looks. */
    private function checkBreaker(): void
    {
        $limit = (int) config('outreach.send.breaker_consecutive_failures', 5);
        $recent = SendLogEntry::query()->whereIn('outcome', [self::SENT, self::DEFERRED, self::FAILED, self::UNKNOWN])
            ->orderByDesc('created_at')->limit($limit)->pluck('outcome');

        if ($recent->count() === $limit && ! $recent->contains(self::SENT)) {
            $this->control->stop(Actor::system(), SendControl::BREAKER, self::SMTP_BREAKER_REASON);
        }
    }

    private function log(Message $message, Sender $sender, string $outcome, ?string $reason, ?int $code, ?string $detail): void
    {
        SendLogEntry::query()->create([
            'message_id' => $message->id,
            'sender_id' => $sender->id,
            'outcome' => $outcome,
            'reason' => $reason,
            'smtp_code' => $code,
            'detail' => $detail,
        ]);
    }
}
