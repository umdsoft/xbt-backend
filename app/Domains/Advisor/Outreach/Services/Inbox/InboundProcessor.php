<?php

declare(strict_types=1);

namespace App\Domains\Advisor\Outreach\Services\Inbox;

use App\Domains\Advisor\Outreach\Models\Contact;
use App\Domains\Advisor\Outreach\Models\Message;
use App\Domains\Advisor\Outreach\Models\Reply;
use App\Domains\Advisor\Outreach\Models\Suppression;
use App\Domains\Advisor\Outreach\Services\AuditLogger;
use App\Domains\Advisor\Outreach\Services\ContactService;
use App\Domains\Advisor\Outreach\Services\Sending\ProviderFamily;
use App\Domains\Advisor\Outreach\Services\Sending\ProviderHolds;
use App\Domains\Advisor\Outreach\Services\Sending\RecipientProvider;
use App\Domains\Advisor\Outreach\Services\Sending\SendControl;
use App\Domains\Advisor\Outreach\Services\Sending\WarmupHold;
use App\Domains\Advisor\Outreach\Services\StageMachine;
use App\Domains\Advisor\Outreach\Support\Actor;
use App\Domains\Advisor\Outreach\Support\Stage;
use Illuminate\Support\Facades\DB;

/**
 * Stores one incoming mail and applies its mechanical consequences
 * (PLAN-send.md §7). Idempotent by the mail's Message-ID. Consequences apply
 * only to mail anchored to a letter we sent (see process()); anything else is
 * stored for review because From/DSN content can be forged.
 *
 *   reply        letter -> replied, rest of the series cancelled, lead -> replied
 *   unsubscribe  contact unsubscribed (one-way), email suppressed, series cancelled
 *   hard bounce  letter -> bounced, series cancelled; a dead address (5.1.x)
 *                also marks the email invalid and suppresses it; high bounce
 *                rate opens the circuit breaker
 *   policy block (5.7.x IP block, or a 5xx refusal at connect: the receiver
 *                refuses our server, not the address) letter back to the
 *                queue for tomorrow, contact untouched, that provider (and its
 *                ProviderFamily) held for 24 h; 3 distinct provider families
 *                a day, blocked since a person last reset the breaker, open it;
 *                a NEW block holds the sending mailbox's warm-up for 48 h
 *   auto_reply / soft bounce  stored only; the series continues
 *
 * Deciding what a reply MEANS (interested / later / declined) is Claude's or a
 * person's job through MCP / UI; this class never reads the text for that.
 */
final class InboundProcessor
{
    /** Dead-address bounces (5.1.x...) above 10% of the last 100 letters (at least 40 sent) stop sending. */
    private const BOUNCE_WINDOW = 100;

    private const BOUNCE_MIN_SENT = 40;

    private const BOUNCE_RATE_LIMIT = 0.10;

    private const OWN_SERVER_RETRY_HOURS = 6;

    /** Distinct provider families refusing our server within 24 hours that stop sending (then our IP is the problem). */
    private const POLICY_BLOCK_PROVIDERS = 3;

    private const AFTER_SEND = [Message::SENT, Message::SEND_UNKNOWN];

    public function __construct(
        private readonly ContactService $contacts,
        private readonly StageMachine $stages,
        private readonly SendControl $control,
        private readonly AuditLogger $audit,
        private readonly RecipientProvider $providers,
        private readonly ProviderHolds $holds,
        private readonly WarmupHold $warmup,
    ) {}

    public function process(InboundMail $mail): ?Reply
    {
        if ($mail->messageId !== null && Reply::query()->where('imap_message_id', $mail->messageId)->exists()) {
            return null;   // already processed
        }

        $letter = $this->matchLetter($mail);
        $contact = $letter?->contact ?? $this->matchContact($mail);

        // Inbound mail is unauthenticated: From and DSN bodies can be forged by
        // anyone. State changes happen only when the mail is anchored to a letter
        // WE sent (its Message-ID, which only the real recipient/MTA knows) and,
        // for bounces, names that letter's own recipient. Everything else is
        // stored and linked for people/Claude to judge, but changes nothing.
        $anchored = $letter !== null && ($mail->kind !== 'bounce' || $this->bounceMatchesLetter($mail, $letter));

        return DB::connection('advisor')->transaction(function () use ($mail, $letter, $contact, $anchored): Reply {
            $reply = Reply::query()->create([
                'message_id' => $letter?->id,
                'company_id' => $contact?->company_id,
                'contact_id' => $contact?->id,
                'kind' => $mail->kind,
                'from_email' => (string) ($mail->fromEmail ?? ''),
                'received_at' => $mail->receivedAt,
                'subject' => $mail->subject === null ? null : mb_substr($mail->subject, 0, 500),
                'body_text' => $mail->text,
                'imap_message_id' => $mail->messageId,
                'in_reply_to' => $mail->references[0] ?? null,
                'classification' => match (true) {
                    $mail->kind === 'auto_reply' => 'auto_reply',
                    ! $anchored => null,      // unverified: a person / Claude decides
                    $mail->kind === 'bounce' => 'bounce',
                    $mail->kind === 'unsubscribe' => 'unsubscribe',
                    default => null,          // left for Claude / a person
                },
            ]);

            $this->audit->log(Actor::system(), 'inbound.received', 'reply', $reply->id, [
                'kind' => $mail->kind, 'message_id' => $letter?->id, 'contact_id' => $contact?->id, 'anchored' => $anchored,
            ]);

            if (! $anchored) {
                return $reply;
            }

            match (true) {
                $mail->kind === 'reply' => $this->onReply($letter, $contact),
                $mail->kind === 'unsubscribe' => $this->onUnsubscribe($letter, $contact),
                $mail->isOwnServerRefusal() => $this->onOwnServerRefusal($letter, $mail),
                $mail->isPolicyBlock() => $this->onPolicyBlock($letter, $mail),
                $mail->isHardBounce() => $this->onHardBounce($letter, $contact, $mail),
                default => null,
            };

            return $reply;
        });
    }

    private function onReply(?Message $letter, ?Contact $contact): void
    {
        if ($letter !== null && in_array($letter->status, self::AFTER_SEND, true)) {
            $letter->forceFill(['status' => Message::REPLIED])->save();
        }
        $this->stopSeries($letter, $contact, 'replied');

        $company = $contact?->company()->lockForUpdate()->first();
        if ($company !== null && $company->stage === Stage::SENT) {
            $this->stages->apply(Actor::system(), $company, Stage::REPLIED, 'reply_received');
        }
    }

    private function onUnsubscribe(?Message $letter, ?Contact $contact): void
    {
        if ($contact === null) {
            return;
        }
        if ($contact->unsubscribed_at === null) {
            $this->contacts->upsert(Actor::system(), ['company_id' => $contact->company_id, 'contact_id' => $contact->id, 'unsubscribed' => true]);
        }
        $this->suppress($contact->email, 'unsubscribed', $letter);
        $this->stopSeries($letter, $contact, 'unsubscribed');
    }

    /**
     * Permanent failure. Only a dead address (5.1.x, 5.2.1, 5.4.4) marks the
     * contact invalid and suppresses it; other permanent failures (mailbox
     * full, content refused...) end this series but keep the address usable.
     */
    private function onHardBounce(?Message $letter, ?Contact $contact, InboundMail $mail): void
    {
        if ($letter !== null && in_array($letter->status, self::AFTER_SEND, true)) {
            $letter->forceFill(['status' => Message::BOUNCED, 'last_error' => 'DSN '.$mail->bounceStatus])->save();
        }
        if ($mail->isAddressBounce()) {
            if ($contact !== null && $contact->email_status !== 'invalid') {
                $this->contacts->upsert(Actor::system(), ['company_id' => $contact->company_id, 'contact_id' => $contact->id, 'email_status' => 'invalid']);
            }
            $this->suppress($mail->bounceRecipient ?? $contact?->email, 'hard_bounce', $letter);
        }
        $this->stopSeries($letter, $contact, 'bounced');
        $this->checkBounceRate();
    }

    /**
     * Our own server declined to deliver (e.g. it required TLS the receiver
     * lacks): the recipient did nothing wrong, so the letter simply goes back
     * to the queue and nobody is held or counted against the breaker.
     */
    private function onOwnServerRefusal(?Message $letter, InboundMail $mail): void
    {
        if ($letter === null || ! in_array($letter->status, self::AFTER_SEND, true)) {
            return;
        }

        $letter->forceFill([
            'status' => Message::APPROVED,
            'scheduled_for' => now()->addHours(self::OWN_SERVER_RETRY_HOURS),
            'last_error' => 'own_server:'.$mail->bounceStatus,
        ])->save();
        $this->audit->log(Actor::system(), 'message.requeued_own_server', 'message', $letter->id, [
            'status' => $mail->bounceStatus, 'diagnostic' => $mail->bounceDiagnostic,
        ]);
    }

    /**
     * The receiver refused our server, not the address: the letter goes back
     * to the queue for the next day, the contact is left alone, and that
     * provider's customers wait 24 h while everyone else is still mailed.
     * Only several unrelated providers refusing us (our IP is the problem)
     * stops sending for a person to look.
     */
    private function onPolicyBlock(?Message $letter, InboundMail $mail): void
    {
        if ($letter === null || ! in_array($letter->status, self::AFTER_SEND, true)) {
            return;
        }

        $reason = ProviderHolds::POLICY_BLOCK.$mail->bounceStatus;
        $letter->forceFill([
            'status' => Message::APPROVED,
            'scheduled_for' => now()->addDay(),
            'last_error' => $reason,
        ])->save();
        $provider = $this->providers->providerThatRefused((string) $letter->contact?->email, $mail->bounceRemoteMta);
        $this->audit->log(Actor::system(), 'message.policy_blocked', 'message', $letter->id, [
            'status' => $mail->bounceStatus, 'provider' => $provider, 'family' => ProviderFamily::of($provider),
        ]);
        $isNewBlock = ! $this->holds->isHeld($provider, now());   // per family: another Proofpoint service already held is not new
        $this->holds->hold($provider, $reason, now());

        // Blocks a person already saw when resetting the breaker do not count again.
        $families = $this->holds->blockingFamilies(now(), $this->control->breakerResetAt());
        if (count($families) >= self::POLICY_BLOCK_PROVIDERS) {
            $this->control->stop(Actor::system(), SendControl::BREAKER, 'receivers_refuse_our_server', ['families' => $families]);
        }

        // A new block while the mailbox is still warming up: hold its level for 48 h (owner rule, 2026-10-10).
        if ($isNewBlock) {
            $this->warmup->apply($letter->sender_id, $provider, $reason, now());
        }
    }

    /**
     * Cancel every not-yet-sent letter to this contact. A reply keeps pending reply letters (answers a person is
     * reviewing); an unsubscribe or a bounce cancels them too (SendGuard would refuse them anyway).
     */
    private function stopSeries(?Message $letter, ?Contact $contact, string $why): void
    {
        $contactId = $contact?->id ?? $letter?->contact_id;
        if ($contactId === null) {
            return;
        }

        $cancelled = Message::query()->where('contact_id', $contactId)
            ->when($why === 'replied', fn ($q) => $q->sequenceLetters())
            ->whereIn('status', [Message::DRAFT, Message::APPROVED])
            ->update(['status' => Message::CANCELLED, 'last_error' => 'series_stopped:'.$why]);

        if ($cancelled > 0) {
            $this->audit->log(Actor::system(), 'series.stopped', 'contact', $contactId, ['reason' => $why, 'cancelled' => $cancelled]);
        }
    }

    private function suppress(?string $email, string $reason, ?Message $letter): void
    {
        if ($email === null || $email === '') {
            return;
        }
        Suppression::query()->firstOrCreate(['email' => strtolower($email)], ['reason' => $reason, 'source_message_id' => $letter?->id]);
    }

    /**
     * Too many DEAD addresses means a bad lead list (and spam-trap risk): stop
     * and let a person look. Other rejections (a group mailbox closed to
     * outsiders, a full mailbox) are set aside per letter and never stop sending.
     */
    private function checkBounceRate(): void
    {
        // A letter taken back as undelivered keeps its sent_at but never reached anyone (outreach:reconcile-undelivered).
        $recent = Message::query()->whereNotNull('sent_at')->where('status', '!=', Message::CANCELLED)->orderByDesc('sent_at')->limit(self::BOUNCE_WINDOW)->get(['status', 'last_error']);
        $dead = $recent->filter(fn (Message $m): bool => $m->status === Message::BOUNCED && self::isDeadAddressError((string) $m->last_error))->count();

        if ($recent->count() >= self::BOUNCE_MIN_SENT && $dead / $recent->count() > self::BOUNCE_RATE_LIMIT) {
            $this->control->stop(Actor::system(), SendControl::BREAKER, 'dead_address_rate_above_10_percent');
        }
    }

    /** `last_error` of a bounced letter is "DSN <status>". */
    public static function isDeadAddressError(string $lastError): bool
    {
        return (bool) preg_match('/^DSN (5\.1\.\d+|5\.2\.1|5\.4\.4)$/', $lastError);
    }

    /** A DSN counts only if it names the recipient of the letter it quotes. */
    private function bounceMatchesLetter(InboundMail $mail, Message $letter): bool
    {
        $recipient = strtolower((string) $letter->contact?->email);

        return $recipient !== '' && ($mail->bounceRecipient === null || $mail->bounceRecipient === $recipient);
    }

    private function matchLetter(InboundMail $mail): ?Message
    {
        return $mail->references === [] ? null
            // Our latest letter in the thread: a reply letter (step 0) answers after the sequence steps it quotes.
            : Message::query()->with('contact')->whereIn('message_id_header', $mail->references)
                ->orderByRaw('letter_kind = ? desc', [Message::KIND_REPLY])->orderByDesc('sequence_step')->orderByRaw('sent_at desc nulls last')->first();
    }

    /** Fallback: a reply from a known contact address (e.g. sent from another client). */
    private function matchContact(InboundMail $mail): ?Contact
    {
        $email = $mail->kind === 'bounce' ? $mail->bounceRecipient : $mail->fromEmail;

        return $email === null ? null : Contact::query()->where('email', strtolower($email))->first();
    }
}
