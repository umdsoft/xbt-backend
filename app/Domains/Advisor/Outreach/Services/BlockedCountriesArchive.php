<?php

declare(strict_types=1);

namespace App\Domains\Advisor\Outreach\Services;

use App\Domains\Advisor\Outreach\Models\Company;
use App\Domains\Advisor\Outreach\Support\Actor;
use App\Domains\Advisor\Outreach\Support\BlockedCountries;
use App\Domains\Advisor\Outreach\Support\RuleViolation;
use App\Domains\Advisor\Outreach\Support\Stage;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Archives the open leads of blocked countries (owner decision 2026-10-02, outreach:archive-blocked-countries): each
 * moves to closed_restricted as the system with the reason `country_blocked`, and its series stop (every letter not
 * sent yet is cancelled through SeriesService::stopAll, the cancel path of a decline). `replied` leads too: replies
 * already received stay visible and incoming ones are still read, but nothing goes out. Closed leads stay as they are.
 */
final class BlockedCountriesArchive
{
    public function __construct(
        private readonly StageMachine $stages,
        private readonly SeriesService $series,
    ) {}

    /** @return Builder<Company> open leads of a blocked country */
    public function candidates(): Builder
    {
        return Company::query()
            ->whereIn('country_code', BlockedCountries::all())
            ->whereNotIn('stage', Stage::CLOSED);
    }

    /** @return array<string, array<string, int>> country => stage => leads, in pipeline order */
    public function counts(): array
    {
        $rows = $this->candidates()->toBase()
            ->selectRaw('country_code, stage, count(*) as leads')->groupBy('country_code', 'stage')->get();
        $order = array_flip(Stage::all());
        $out = [];
        foreach ($rows->sortBy(fn (object $r): string => $r->country_code.sprintf('%03d', $order[$r->stage] ?? 999)) as $row) {
            $out[(string) $row->country_code][(string) $row->stage] = (int) $row->leads;
        }

        return $out;
    }

    /** @return array{archived: int, cancelled: int, skipped: int} */
    public function archive(): array
    {
        $result = ['archived' => 0, 'cancelled' => 0, 'skipped' => 0];
        foreach ($this->candidates()->orderBy('id')->pluck('id') as $id) {
            try {
                $cancelled = $this->archiveOne((string) $id);
            } catch (RuleViolation $e) {
                Log::warning('outreach.blocked_countries.skipped', ['company' => $id, 'reason' => $e->getMessage()]);
                $cancelled = null;
            }
            if ($cancelled === null) {
                $result['skipped']++;

                continue;
            }
            $result['archived']++;
            $result['cancelled'] += $cancelled;
        }

        return $result;
    }

    /** @return int|null letters cancelled, or null when the lead changed since it was selected */
    private function archiveOne(string $id): ?int
    {
        return DB::connection('advisor')->transaction(function () use ($id): ?int {
            $company = Company::query()->whereKey($id)->lockForUpdate()->first();
            if ($company === null || Stage::isClosed($company->stage) || ! BlockedCountries::blocks($company->country_code)) {
                return null;
            }
            $cancelled = $this->series->stopAll(Actor::system(), $company, BlockedCountries::REASON);
            $this->stages->apply(Actor::system(), $company, Stage::CLOSED_RESTRICTED, BlockedCountries::REASON);

            return $cancelled;
        });
    }
}
