<?php

declare(strict_types=1);

namespace App\Domains\Advisor\Outreach\Services;

use App\Domains\Advisor\Outreach\Models\Company;
use App\Domains\Advisor\Outreach\Models\Message;
use App\Domains\Advisor\Outreach\Services\Sending\SendPace;
use App\Domains\Advisor\Outreach\Support\Actor;
use App\Domains\Advisor\Outreach\Support\Stage;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Daily dynamics for the statistics charts, per Tashkent day, scoped to the
 * leads the actor may see.
 *
 * `created_at`/`updated_at` are timestamps without time zone holding UTC;
 * `sent_at`, `approved_at`, `received_at` are timestamptz — each is turned
 * into a Tashkent calendar day accordingly.
 */
final class StatsTimeline
{
    public const MAX_DAYS = 90;

    private const ZONE = 'Asia/Tashkent';

    public function __construct(
        private readonly OutreachGate $gate,
        private readonly SendPace $pace,
    ) {}

    /** @return array<string, mixed> */
    public function daily(Actor $actor, int $days, Carbon $now): array
    {
        $days = max(1, min(self::MAX_DAYS, $days));
        $today = $now->copy()->setTimezone(self::ZONE)->startOfDay();
        $from = $today->copy()->subDays($days - 1);
        $companies = $this->gate->observeScope(Company::query(), $actor)->select('id');

        $metrics = [
            'leads' => $this->perDay($this->table('outreach_companies as x')->whereIn('x.id', $companies), 'x.created_at', false, $from),
            'contacts' => $this->perDay($this->table('outreach_contacts as x')->whereIn('x.company_id', $companies), 'x.created_at', false, $from),
            'drafted' => $this->perDay($this->letters($companies), 'x.created_at', false, $from),
            'approved' => $this->perDay($this->letters($companies), 'x.approved_at', true, $from),
            'sent' => $this->perDay($this->delivered($companies), 'x.sent_at', true, $from),
            'bounced' => $this->perDay($this->letters($companies)->where('x.status', 'bounced'), 'x.sent_at', true, $from),
            'replies' => $this->perDay($this->table('outreach_replies as x')->whereIn('x.company_id', $companies)->where('x.kind', 'reply'), 'x.received_at', true, $from),
            'positive' => $this->perDay($this->table('outreach_replies as x')->whereIn('x.company_id', $companies)->where('x.classification', 'interested'), 'x.received_at', true, $from),
            'meetings' => $this->perDay($this->table('outreach_meetings as x')->whereIn('x.company_id', $companies)->whereIn('x.status', ['booked', 'done']), 'x.created_at', false, $from),
        ];

        $series = [];
        for ($d = $from->copy(); $d->lessThanOrEqualTo($today); $d->addDay()) {
            $date = $d->toDateString();
            $series[] = ['date' => $date] + array_map(fn (array $m): int => (int) ($m[$date] ?? 0), $metrics);
        }

        $byStage = $this->table('outreach_companies as x')->whereIn('x.id', $companies)
            ->selectRaw('x.stage, count(*) as n')->groupBy('x.stage')->pluck('n', 'stage');

        $hourly = $this->delivered($companies)->whereRaw('('.$this->day('x.sent_at', true).') = ?', [$today->toDateString()])
            ->selectRaw('extract(hour from x.sent_at at time zone \''.self::ZONE.'\')::int as h, count(*) as n')
            ->groupBy('h')->pluck('n', 'h');

        return [
            'days' => $series,
            'by_stage' => array_map(fn (string $s): int => (int) ($byStage[$s] ?? 0), array_combine(Stage::all(), Stage::all())),
            'hourly_today' => array_map(fn (int $h): array => ['hour' => $h, 'sent' => (int) ($hourly[$h] ?? 0)], range(0, 23)),
            'pace' => $actor->user !== null && $this->gate->can($actor->user, OutreachGate::APPROVE) ? [
                'daily_cap' => $this->pace->dailyCapacity($now),
                'hourly_cap' => $this->pace->hourlyCap($now),
                'sent_today' => (int) array_sum($hourly->all()),
            ] : null,
        ];
    }

    /** @return array<string, int> Tashkent date => count, from $from on */
    private function perDay(Builder $q, string $column, bool $withZone, Carbon $from): array
    {
        $day = $this->day($column, $withZone);

        return $q->whereNotNull($column)->whereRaw("({$day}) >= ?", [$from->toDateString()])
            ->selectRaw("({$day})::text as d, count(*) as n")->groupBy('d')->pluck('n', 'd')
            ->map(fn ($n): int => (int) $n)->all();
    }

    /** SQL for the Tashkent calendar day of a column (timestamptz, or UTC stored without zone). */
    private function day(string $column, bool $withZone): string
    {
        return $withZone
            ? "({$column} at time zone '".self::ZONE."')::date"
            : "(({$column} at time zone 'UTC') at time zone '".self::ZONE."')::date";
    }

    private function letters($companies): Builder
    {
        // Cold-sequence letters only: reply letters answer people and are not outreach volume.
        return $this->table('outreach_messages as x')
            ->where('x.letter_kind', Message::KIND_SEQUENCE)
            ->join('outreach_contacts as xc', 'xc.id', '=', 'x.contact_id')
            ->whereIn('xc.company_id', $companies);
    }

    /** Letters that left the mail server: a letter taken back as undelivered keeps its sent_at only as history. */
    private function delivered($companies): Builder
    {
        return $this->letters($companies)->where('x.status', '!=', Message::CANCELLED);
    }

    private function table(string $table): Builder
    {
        return DB::connection('advisor')->table($table);
    }
}
