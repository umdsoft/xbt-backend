<?php

declare(strict_types=1);

namespace App\Domains\Advisor\Outreach\Services\Reconcile;

use App\Domains\Advisor\Outreach\Models\Message;
use Illuminate\Support\Carbon;
use InvalidArgumentException;

/**
 * The mail-server outage and what reached recipients around it (outreach:reconcile-undelivered, 2026-10-09).
 *
 *   undelivered  marked sent with sent_at in [from, to), not released by hand after the fix (neither section)
 *   delivered    replied to, or sent outside the window, or released by hand and delivered
 *   went out     anything that left or may have left the mail server: sent / replied / send_unknown / sending,
 *                except the undelivered (a bounced letter released by hand counts: the inbox poller owns it)
 */
final class ReconcileWindow
{
    /** @var array<string, true> */
    private readonly array $delivered;

    /** @var array<string, true> */
    private readonly array $listed;

    /**
     * @param  list<string>  $deliveredIds  lower-case Message-IDs released by hand and delivered
     * @param  list<string>  $bouncedIds  lower-case Message-IDs released by hand that bounced
     * @param  list<string>  $cancelOnly  country codes whose letters are only cancelled (owner decision 3: IN)
     */
    public function __construct(
        public readonly Carbon $from,
        public readonly Carbon $to,
        array $deliveredIds,
        array $bouncedIds,
        public readonly array $cancelOnly,
    ) {
        if (! $from->lessThan($to)) {
            throw new InvalidArgumentException('--from must be before --to.');
        }
        $this->delivered = array_fill_keys($deliveredIds, true);
        $this->listed = array_fill_keys([...$deliveredIds, ...$bouncedIds], true);
    }

    public function releasedAndDelivered(Message $m): bool
    {
        return isset($this->delivered[self::id($m)]);
    }

    public function isUndelivered(Message $m): bool
    {
        return $m->status === Message::SENT && $this->inWindow($m) && ! isset($this->listed[self::id($m)]);
    }

    public function isDelivered(Message $m): bool
    {
        return $m->status === Message::REPLIED
            || ($m->status === Message::SENT && $m->sent_at !== null && (! $this->inWindow($m) || $this->releasedAndDelivered($m)));
    }

    public function wentOut(Message $m): bool
    {
        return in_array($m->status, [Message::SENT, Message::REPLIED, Message::SEND_UNKNOWN, Message::SENDING], true)
            && ! $this->isUndelivered($m);
    }

    /** When a delivered letter really reached its recipient: the fix moment for one released by hand. */
    public function deliveredAt(Message $m): Carbon
    {
        $at = Carbon::parse($m->sent_at);

        return $this->releasedAndDelivered($m) && $at->lessThan($this->to) ? $this->to->copy() : $at;
    }

    /** @return list<string> */
    public function listedIds(): array
    {
        return array_keys($this->listed);
    }

    /** @return list<string> */
    public function deliveredIds(): array
    {
        return array_keys($this->delivered);
    }

    private function inWindow(Message $m): bool
    {
        return $m->sent_at !== null && $m->sent_at->greaterThanOrEqualTo($this->from) && $m->sent_at->lessThan($this->to);
    }

    private static function id(Message $m): string
    {
        return strtolower(trim((string) $m->message_id_header, '<> '));
    }
}
