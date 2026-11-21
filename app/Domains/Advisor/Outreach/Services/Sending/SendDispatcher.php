<?php

declare(strict_types=1);

namespace App\Domains\Advisor\Outreach\Services\Sending;

use App\Domains\Advisor\Outreach\Models\Message;
use App\Domains\Advisor\Outreach\Models\Sender;
use App\Domains\Advisor\Outreach\Models\SendLogEntry;
use App\Domains\Advisor\Outreach\Services\AuditLogger;
use App\Domains\Advisor\Outreach\Support\Actor;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * One scheduler tick (every minute): walks the approved queue oldest-first and
 * sends up to `outreach.send.batch` letters that pass SendGuard, fall inside
 * the recipient's business hours and fit the mailbox and recipient-domain caps.
 *
 * The claim (approved -> sending) is an atomic conditional UPDATE, so two
 * overlapping runs can never send the same letter twice.
 *
 * Reply letters (letter_kind `reply`) never count toward or wait for the cold
 * caps: they are sent on approval (sendReplyLetter) or, if that could not
 * happen, first thing in the next tick that may send.
 */
final class SendDispatcher
{
    private const SCAN_FACTOR = 20;

    private const PROVIDER_RECHECK_HOURS = 3;

    /**
     * Breakers that close themselves after this many minutes, by reason. Others
     * (a bad lead list) wait for a person.
     */
    private const SELF_CLOSING_BREAKERS = [
        LetterSender::SMTP_BREAKER_REASON => 30,
        // Refusing gateways are held 24 h each (ProviderHolds), so after a cool-down the
        // rest are mailed again; a new refusal opens it again (owner, 2026-11-21).
        'receivers_refuse_our_server' => 180,
    ];

    /** At most this many waiting reply letters per tick (they are few: one per answered reply). */
    private const REPLY_LETTERS_PER_TICK = 20;

    /** sendReplyLetter(): sending is off, the letter stays approved. */
    public const MODE_OFF = 'mode_off';

    public function __construct(
        private readonly SendGuard $guard,
        private readonly SendControl $control,
        private readonly SenderPool $pool,
        private readonly SendWindow $window,
        private readonly LetterSender $letters,
        private readonly AuditLogger $audit,
    ) {}

    /** @return array<string, int> counts per outcome for this run */
    public function run(Carbon $now): array
    {
        $counts = [];

        $this->retrySelfClosingBreaker($now);
        if (! $this->enabled() || $this->control->stopReason() !== null) {
            return $counts;
        }

        // Approved reply letters first, outside every cold-sequence cap (they normally went out on approval;
        // these waited for a pause, the breaker, mode off or an SMTP retry).
        foreach ($this->dueReplyLetters($now) as $letter) {
            $outcome = $this->sendReplyLetter($letter, $now);
            $counts[$outcome] = ($counts[$outcome] ?? 0) + 1;
        }

        $batch = max(1, (int) config('outreach.send.batch', 10));
        $limit = min($batch, $this->hourlyRoom($now) ?? $batch);
        if ($limit === 0) {
            return $counts;
        }

        foreach ($this->due($now, $batch * self::SCAN_FACTOR) as $message) {
            if (($counts[LetterSender::SENT] ?? 0) + ($counts[LetterSender::FAILED] ?? 0) + ($counts[LetterSender::UNKNOWN] ?? 0) >= $limit) {
                break;
            }

            $outcome = $this->handle($message, $now);
            if ($outcome === 'no_capacity') {
                break;
            }
            $counts[$outcome] = ($counts[$outcome] ?? 0) + 1;
        }

        return $counts;
    }

    /**
     * Letters still allowed in the last 60 minutes (all mailboxes together),
     * or null when no hourly cap is set. Spreads the day's volume evenly,
     * which receivers treat as normal traffic rather than a burst.
     */
    private function hourlyRoom(Carbon $now): ?int
    {
        $cap = app(SendPace::class)->hourlyCap($now);
        if ($cap === null) {
            return null;
        }

        $used = Message::query()->sequenceLetters()
            ->whereIn('status', [Message::SENDING, Message::SENT, Message::REPLIED, Message::BOUNCED, Message::SEND_UNKNOWN])
            ->where('claimed_at', '>', $now->copy()->subHour()->format('Y-m-d H:i:sP'))
            ->count();

        return max(0, $cap - $used);
    }

    /**
     * Our own SMTP failing (network, Mailcow restart) or a few security
     * gateways refusing our IP is usually temporary: after a cool-down the
     * breaker closes itself and the next failures, if any, open it again.
     * A breaker for a bad lead list stays closed until a person looks.
     */
    private function retrySelfClosingBreaker(Carbon $now): void
    {
        $breaker = $this->control->get(SendControl::BREAKER);
        $cooldown = self::SELF_CLOSING_BREAKERS[$breaker['reason'] ?? ''] ?? null;
        if ($breaker === null || $cooldown === null) {
            return;
        }
        if (Carbon::parse((string) $breaker['at'])->addMinutes($cooldown)->lessThanOrEqualTo($now)) {
            $this->control->clear(Actor::system(), SendControl::BREAKER);
        }
    }

    /**
     * Sends one approved reply letter now (owner design 2026-10-13): through SendGuard and the same claim, SMTP
     * path, send log and Sent copy as every letter, but outside the daily, hourly, warm-up and per-domain caps and
     * the recipient's business hours — a person just approved a 1:1 answer. Returns `mode_off` while sending is off
     * (the letter stays approved), else the guard's action or LetterSender's outcome.
     */
    public function sendReplyLetter(Message $letter, Carbon $now): string
    {
        $letter = $letter->fresh(['contact.company.country']);
        if ($letter === null || ! $letter->isReplyLetter()) {
            return 'not_a_reply_letter';
        }
        if (! $this->enabled()) {
            return self::MODE_OFF;
        }

        $decision = $this->guard->check($letter);
        if (! $decision->allowsSending()) {
            return $this->apply($letter, $decision, $now);
        }

        $sender = $this->replySender($letter);
        if ($sender === null) {
            $this->recordHoldOnce($letter, 'no_sender');

            return 'no_sender';
        }
        if (! $this->claim($letter, $sender->id, $now)) {
            return 'claimed_elsewhere';
        }

        return $this->letters->deliver($letter->fresh(['contact.company.country']), $sender, $now);
    }

    /** The mailbox our conversation with this contact came from, if still usable; else the first usable one. Caps do not apply. */
    private function replySender(Message $letter): ?Sender
    {
        $usable = Sender::query()->where('active', true)->whereNull('paused_at')->orderBy('email')->get();
        $previous = Message::query()->where('contact_id', $letter->contact_id)->whereNotNull('sender_id')
            ->whereNotNull('sent_at')->orderByDesc('sent_at')->value('sender_id');

        return $usable->firstWhere('id', $previous) ?? $usable->first();
    }

    /** @return Collection<int, Message> */
    private function dueReplyLetters(Carbon $now)
    {
        return Message::query()->replyLetters()
            ->where('status', Message::APPROVED)
            ->where(fn (Builder $q) => $q->whereNull('scheduled_for')->orWhere('scheduled_for', '<=', $now->format('Y-m-d H:i:sP')))
            ->orderBy('approved_at')->orderBy('id')
            ->limit(self::REPLY_LETTERS_PER_TICK)->get();
    }

    private function handle(Message $message, Carbon $now): string
    {
        // Re-read: an earlier letter of this run may have changed the lead's
        // stage or scheduled this follow-up for later.
        $message = $message->fresh(['contact.company.country']);
        if ($message === null || ($message->scheduled_for !== null && $message->scheduled_for->greaterThan($now))) {
            return 'not_due';
        }

        $decision = $this->guard->check($message);

        if (! $decision->allowsSending()) {
            return $this->apply($message, $decision, $now);
        }

        $contact = $message->contact;
        if (! $this->window->isOpen($contact->company->country?->timezone, $now)) {
            return 'outside_window';
        }
        if ($this->domainSentToday($contact->email, $now) >= (int) config('outreach.send.per_domain_daily', 2)) {
            return 'domain_cap';
        }

        $sender = $this->pool->pick($now);
        if ($sender === null) {
            return 'no_capacity';
        }

        if (! $this->claim($message, $sender->id, $now)) {
            return 'claimed_elsewhere';
        }
        $this->pool->markUsed($sender, $now);

        return $this->letters->deliver($message->fresh(['contact.company.country']), $sender, $now);
    }

    private function claim(Message $message, string $senderId, Carbon $now): bool
    {
        return Message::query()->whereKey($message->id)->where('status', Message::APPROVED)->update([
            'status' => Message::SENDING,
            'claim_id' => (string) Str::uuid(),
            'claimed_at' => $now->format('Y-m-d H:i:sP'),
            'sender_id' => $senderId,
        ]) === 1;
    }

    private function apply(Message $message, GuardDecision $decision, Carbon $now): string
    {
        // A provider hold lasts hours: step out of the scan window so held
        // letters never crowd out the ones that can go now.
        if ($decision->action === GuardDecision::HOLD && $decision->reason === SendGuard::PROVIDER_HELD) {
            $message->forceFill(['scheduled_for' => $now->copy()->addHours(self::PROVIDER_RECHECK_HOURS)])->save();
        }

        switch ($decision->action) {
            case GuardDecision::CANCEL:
                $message->forceFill(['status' => Message::CANCELLED, 'last_error' => $decision->reason])->save();
                $this->record($message, 'cancelled', $decision->reason);
                $this->audit->log(Actor::system(), 'message.cancelled', 'message', $message->id, ['reason' => $decision->reason]);
                break;
            case GuardDecision::REVERT:
                $message->forceFill(['status' => Message::DRAFT, 'approved_by_user_id' => null, 'approved_at' => null, 'last_error' => $decision->reason])->save();
                $this->record($message, 'reverted', $decision->reason);
                $this->audit->log(Actor::system(), 'message.reverted_to_draft', 'message', $message->id, ['reason' => $decision->reason]);
                break;
            case GuardDecision::HOLD:
                $this->recordHoldOnce($message, (string) $decision->reason);
                break;
        }

        return $decision->action;
    }

    /** A held letter is re-checked every minute; log only when the reason changes. */
    private function recordHoldOnce(Message $message, string $reason): void
    {
        $last = SendLogEntry::query()->where('message_id', $message->id)->orderByDesc('created_at')->first(['outcome', 'reason']);

        if ($last === null || $last->outcome !== 'held' || $last->reason !== $reason) {
            $this->record($message, 'held', $reason);
        }
    }

    private function record(Message $message, string $outcome, ?string $reason): void
    {
        SendLogEntry::query()->create(['message_id' => $message->id, 'outcome' => $outcome, 'reason' => $reason]);
    }

    /** @return Collection<int, Message> */
    private function due(Carbon $now, int $limit)
    {
        return Message::query()->with('contact.company.country')->sequenceLetters()
            ->where('status', Message::APPROVED)
            ->where(fn (Builder $q) => $q->whereNull('scheduled_for')->orWhere('scheduled_for', '<=', $now->format('Y-m-d H:i:sP')))
            // A bulk approval gives many letters the same approved_at: the id keeps the order stable.
            ->orderBy('approved_at')->orderBy('sequence_step')->orderBy('id')
            ->limit($limit)->get();
    }

    private function domainSentToday(?string $email, Carbon $now): int
    {
        $domain = strtolower(substr((string) strrchr((string) $email, '@'), 1));
        $day = $this->pool->day($now);

        return Message::query()->sequenceLetters()
            ->whereIn('status', [Message::SENDING, Message::SENT, Message::REPLIED, Message::BOUNCED, Message::SEND_UNKNOWN])
            ->where('claimed_at', '>=', $day->format('Y-m-d H:i:sP'))
            ->whereHas('contact', fn (Builder $c) => $c->whereRaw("lower(split_part(email, '@', 2)) = ?", [$domain]))
            ->count();
    }

    /** Off by default; live mode refuses to run without the legally required sender identity. */
    private function enabled(): bool
    {
        $mode = (string) config('outreach.send.mode', 'off');

        if ($mode === 'test') {
            return (string) config('outreach.send.test_recipient') !== '';
        }

        if ($mode === 'live') {
            $missing = SenderIdentity::missingForLive();
            if ($missing !== []) {
                Log::error('outreach.send: live mode without sender identity ('.implode(', ', $missing).'); nothing sent.');

                return false;
            }

            return true;
        }

        return false;
    }
}
