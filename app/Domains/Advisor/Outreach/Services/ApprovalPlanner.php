<?php

declare(strict_types=1);

namespace App\Domains\Advisor\Outreach\Services;

use App\Domains\Advisor\Outreach\Support\BlockedCountries;
use App\Domains\Advisor\Outreach\Support\LetterTiers;
use App\Domains\Advisor\Outreach\Models\Company;
use App\Domains\Advisor\Outreach\Models\Message;
use App\Domains\Advisor\Outreach\Models\Sender;
use App\Domains\Advisor\Outreach\Services\Sending\SenderPool;
use App\Domains\Advisor\Outreach\Support\Actor;
use App\Domains\Advisor\Outreach\Support\Stage;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * What a person should approve today (docs/outreach/API-approvals-plan-board.md).
 *
 * Every draft is in exactly one bucket:
 * - today     letter 1, or a follow-up whose day has come (letter 1 sent, scheduled_for before tonight);
 * - upcoming  a follow-up still waiting for letter 1 or for its day;
 * - blocked   approval or sending would refuse it (the `check` says why).
 *
 * The checks mirror ApprovalService::assertApprovable and SendGuard, so the
 * queue never offers a letter that approval or the sender would refuse.
 */
final class ApprovalPlanner
{
    public const TODAY = 'today';

    public const UPCOMING = 'upcoming';

    public const BLOCKED = 'blocked';

    public const VIEWS = [self::TODAY, self::UPCOMING, self::BLOCKED];

    /** SendGuard: letter 1 goes out in these lead stages (a second contact's letter 1 in `sent` too). */
    private const FIRST_LETTER_STAGES = [Stage::AWAITING_APPROVAL, Stage::SENT];

    /** SendGuard holds letters of leads not yet at "awaiting approval". */
    private const NOT_READY_STAGES = [Stage::FOUND, Stage::VERIFIED, Stage::SANCTIONS_REVIEW];

    /** Earlier letter still on its way: the follow-up waits (SendGuard holds; a rejected letter 1 gets rewritten). */
    private const PREVIOUS_PENDING = [Message::DRAFT, Message::APPROVED, Message::SENDING, Message::REJECTED];

    public function __construct(
        private readonly SenderPool $pool,
        private readonly OutreachGate $gate,
    ) {}

    /**
     * Drafts of one view in that view's order. Each row carries `bucket` and `blocked_check`.
     *
     * @param  array{country?: ?string, tier?: ?string, owner?: ?string}  $filters
     */
    public function query(Actor $actor, string $view, array $filters, Carbon $now): Builder
    {
        $q = $this->drafts($actor, $filters, $now)->whereRaw('('.$this->bucketSql().') = ?', [$this->tonight($now), $view]);

        return match ($view) {
            self::TODAY => $q
                ->orderByRaw('case when m.sequence_step > 1 then 0 else 1 end')         // follow-ups are time-sensitive
                ->orderByRaw('m.scheduled_for asc nulls last')                           // oldest due first
                ->orderByRaw("case c.tier when 'A' then 0 when 'B' then 1 else 2 end")
                ->orderByRaw('c.icp_score desc nulls last')
                ->orderBy('m.created_at')->orderBy('m.id'),
            self::UPCOMING => $q->orderByRaw('m.scheduled_for asc nulls last')->orderBy('m.created_at')->orderBy('m.id'),
            default => $q->orderBy('m.created_at')->orderBy('m.id'),
        };
    }

    /**
     * Today's numbers: sending capacity, what is due, what waits, what is blocked,
     * and how many letters to approve today.
     *
     * @param  array{country?: ?string, tier?: ?string, owner?: ?string}  $filters
     * @return array<string, mixed>
     */
    public function plan(Actor $actor, array $filters, Carbon $now): array
    {
        $day = $this->pool->day($now);
        $capacity = $this->capacity($now);

        $rows = DB::connection('advisor')->query()->fromSub($this->drafts($actor, $filters, $now), 'd')
            ->selectRaw('bucket, blocked_check, (sequence_step > 1) as follow_up, count(*) as n, min(scheduled_for) as next_due')
            ->groupBy('bucket', 'blocked_check', DB::raw('(sequence_step > 1)'))
            ->get();

        $count = fn (string $bucket, ?bool $followUp = null): int => (int) $rows
            ->filter(fn (object $r): bool => $r->bucket === $bucket && ($followUp === null || (bool) $r->follow_up === $followUp))
            ->sum('n');
        $nextDue = $rows->where('bucket', self::UPCOMING)->pluck('next_due')->filter()->min();
        $due = $count(self::TODAY);

        [$suggested, $basis] = $capacity['total'] > 0
            ? [min($capacity['free'], $due), 'capacity']
            : [min((int) config('outreach.send.default_daily_approvals', 50), $due), 'default'];

        return [
            'day' => $day->toDateString(),
            'timezone' => $day->getTimezone()->getName(),
            'mode' => (string) config('outreach.send.mode', 'off'),
            'capacity' => $capacity,
            'due' => ['total' => $due, 'follow_ups' => $count(self::TODAY, true), 'first_letters' => $count(self::TODAY, false)],
            'upcoming' => [
                'total' => $count(self::UPCOMING),
                'next_due_at' => $nextDue === null ? null : Carbon::parse($nextDue)->setTimezone($day->getTimezone())->toIso8601String(),
            ],
            'blocked' => [
                'total' => $count(self::BLOCKED),
                // An object even when empty ({} not []), as the contract says.
                'by_check' => (object) $rows->where('bucket', self::BLOCKED)->groupBy('blocked_check')->map(fn ($g): int => (int) $g->sum('n'))->all(),
            ],
            'suggested' => $suggested,
            'suggested_basis' => $basis,
        ];
    }

    /** Whole days a due follow-up is late (0 when due today or undated). */
    public function overdueDays(?Carbon $dueAt, Carbon $now): int
    {
        if ($dueAt === null) {
            return 0;
        }

        return max(0, (int) $this->pool->day($dueAt)->diffInDays($this->pool->day($now)));
    }

    /**
     * Today's warm-up caps of usable mailboxes, what they already sent today,
     * approved letters that will still go today, and the room left.
     *
     * @return array{total: int, sent_today: int, queued_today: int, free: int}
     */
    private function capacity(Carbon $now): array
    {
        $day = $this->pool->day($now);
        $senders = Sender::query()->get()->filter(fn (Sender $s): bool => $s->isUsable());

        $total = $sent = $room = 0;
        foreach ($senders as $sender) {
            $cap = $sender->capOn($day);
            $used = $this->pool->usedOn($sender, $day);
            $total += $cap;
            $sent += $used;
            $room += max(0, $cap - $used);
        }

        $queued = Message::query()->sequenceLetters()->where('status', Message::APPROVED)
            ->where(fn (Builder $q) => $q
                ->where(fn (Builder $first) => $first->whereNull('scheduled_for')->where('sequence_step', '<=', 1))
                ->orWhere('scheduled_for', '<', $this->tonight($now)))
            ->count();

        return ['total' => $total, 'sent_today' => $sent, 'queued_today' => $queued, 'free' => max(0, $room - $queued)];
    }

    /** @param  array{country?: ?string, tier?: ?string, owner?: ?string}  $filters */
    private function drafts(Actor $actor, array $filters, Carbon $now): Builder
    {
        return Message::query()->from('outreach_messages as m')
            ->join('outreach_contacts as ct', 'ct.id', '=', 'm.contact_id')
            ->join('outreach_companies as c', 'c.id', '=', 'ct.company_id')
            ->leftJoin('outreach_countries as k', 'k.code', '=', 'c.country_code')
            ->leftJoin('outreach_messages as p', fn ($j) => $j->on('p.series_id', '=', 'm.series_id')
                ->on('p.sequence_step', '=', DB::raw('m.sequence_step - 1')))
            ->where('m.status', Message::DRAFT)
            ->where('m.letter_kind', Message::KIND_SEQUENCE)   // reply letters are reviewed in «Жавоблар»
            ->whereIn('c.id', $this->gate->scope(Company::query(), $actor)->select('id'))   // only leads the actor may see
            ->when($filters['country'] ?? null, fn (Builder $q, string $v) => $q->where('c.country_code', strtoupper($v)))
            ->when($filters['tier'] ?? null, fn (Builder $q, string $v) => $q->where('c.tier', $v))
            ->when($filters['owner'] ?? null, fn (Builder $q, string $v) => $q->where('c.owner_user_id', $v))
            ->select('m.*')
            ->selectRaw('('.$this->checkSql().') as blocked_check')
            ->selectRaw('('.$this->bucketSql().') as bucket', [$this->tonight($now)]);
    }

    /**
     * First failing rule: ApprovalService's refusals in its order, then what
     * SendGuard would hold or cancel (sanctions not checked clear, lead stage,
     * series continuity) — with SendGuard's reason names.
     */
    private function checkSql(): string
    {
        $in = static fn (array $values): string => "'".implode("','", $values)."'";
        // Codes are validated two-letter ISO codes (BlockedCountries); none blocked: no rule.
        $blocked = BlockedCountries::all() === []
            ? ''
            : ' when c.country_code in ('.$in(BlockedCountries::all()).") then '".BlockedCountries::REASON."'";

        return 'case'
            ." when coalesce(ct.do_not_contact, false) or ct.unsubscribed_at is not null or ct.email_status = 'invalid' then 'contact_inactive'"
            ." when c.sanctions_status = 'hit' or c.stage = '".Stage::BLOCKED_SANCTIONS."' then 'sanctions'"
            .' when c.stage in ('.$in(Stage::CLOSED).") then 'lead_closed'"
            .' when c.tier is null or c.tier not in ('.$in(LetterTiers::all()).") then 'low_tier'"
            ." when k.code is null or k.excluded then 'country_excluded'"
            .$blocked
            ." when c.sanctions_status is distinct from 'clear' then 'sanctions_unchecked'"
            .' when c.stage in ('.$in(self::NOT_READY_STAGES).") then 'stage_not_ready'"
            .' when c.stage not in ('.$in(self::FIRST_LETTER_STAGES).") then 'series_stopped'"   // the lead is already in a conversation
            ." when m.sequence_step > 1 and p.id is null then 'series_broken'"
            .' when m.sequence_step > 1 and p.status not in ('.$in([...self::PREVIOUS_PENDING, Message::SENT]).") then 'series_stopped'"
            .' else null end';
    }

    /** Needs one binding: end of today (tonight). */
    private function bucketSql(): string
    {
        return 'case'
            .' when ('.$this->checkSql().") is not null then 'blocked'"
            ." when m.sequence_step <= 1 then 'today'"
            // No date on a follow-up whose letter before it went out: due now (SendDispatcher sends it once approved).
            ." when p.status = '".Message::SENT."' and c.stage = '".Stage::SENT."' and (m.scheduled_for is null or m.scheduled_for < ?::timestamptz) then 'today'"
            ." else 'upcoming' end";
    }

    private function tonight(Carbon $now): string
    {
        return $this->pool->day($now)->addDay()->format('Y-m-d H:i:sP');
    }
}
