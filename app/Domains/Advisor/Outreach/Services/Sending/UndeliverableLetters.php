<?php

declare(strict_types=1);

namespace App\Domains\Advisor\Outreach\Services\Sending;

use App\Domains\Advisor\Outreach\Models\Company;
use App\Domains\Advisor\Outreach\Models\Message;
use App\Domains\Advisor\Outreach\Services\Inbox\InboundProcessor;
use App\Domains\Advisor\Outreach\Services\OutreachGate;
use App\Domains\Advisor\Outreach\Support\Actor;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;

/**
 * Letters the campaign stepped over instead of stopping for: set aside with
 * the reason, so a person (UI) or Claude (MCP) can find another contact.
 *
 *  address_dead      bounce: the address does not exist (5.1.x, 5.2.1, 5.4.4)
 *  rejected          bounce: the receiver refused this address (e.g. 5.4.1 group mailbox)
 *  send_failed       our SMTP gave up after retries
 *  contact_inactive  cancelled: the contact opted out / was marked do-not-contact
 *  suppressed        cancelled: the address is on the suppression list
 *  provider_held     waiting: the recipient's mail provider refuses our server for now
 */
final class UndeliverableLetters
{
    public const DAYS = 30;

    private const CANCEL_REASONS = ['contact_inactive', 'suppressed'];

    public function __construct(private readonly OutreachGate $gate) {}

    public function query(Actor $actor, Carbon $now): Builder
    {
        $companies = $this->gate->scope(Company::query(), $actor)->select('id');

        return Message::query()->with('contact.company')
            ->whereHas('contact', fn (Builder $c) => $c->whereIn('company_id', $companies))
            ->where('updated_at', '>=', $now->copy()->subDays(self::DAYS)->format('Y-m-d H:i:sP'))
            ->where(fn (Builder $q) => $q
                ->whereIn('status', [Message::BOUNCED, Message::FAILED])
                ->orWhere(fn (Builder $c) => $c->where('status', Message::CANCELLED)->whereIn('last_error', self::CANCEL_REASONS))
                ->orWhere(fn (Builder $h) => $h->where('status', Message::APPROVED)
                    ->where('scheduled_for', '>', $now->format('Y-m-d H:i:sP'))
                    ->whereExists(fn ($l) => $l->selectRaw('1')->from('outreach_send_log')
                        ->whereColumn('outreach_send_log.message_id', 'outreach_messages.id')
                        ->where('outreach_send_log.reason', SendGuard::PROVIDER_HELD))))
            ->orderByDesc('updated_at')->orderBy('id');
    }

    /** @return array<string, mixed> */
    public function present(Message $m): array
    {
        $company = $m->contact?->company;

        return [
            'message_id' => $m->id,
            'company_id' => $company?->id,
            'company_name' => $company?->name,
            'domain' => $company?->domain,
            'contact_id' => $m->contact_id,
            'contact_email' => $m->contact?->email,
            'step' => $m->sequence_step,
            'status' => $m->status,
            'reason' => self::reason($m),
            'detail' => $m->status === Message::APPROVED ? SendGuard::PROVIDER_HELD : $m->last_error,
            'retry_at' => $m->status === Message::APPROVED ? $m->scheduled_for?->toIso8601String() : null,
            'at' => $m->updated_at?->toIso8601String(),
        ];
    }

    public static function reason(Message $m): string
    {
        return match ($m->status) {
            Message::BOUNCED => InboundProcessor::isDeadAddressError((string) $m->last_error) ? 'address_dead' : 'rejected',
            Message::FAILED => 'send_failed',
            Message::APPROVED => 'provider_held',
            default => (string) $m->last_error,
        };
    }
}
