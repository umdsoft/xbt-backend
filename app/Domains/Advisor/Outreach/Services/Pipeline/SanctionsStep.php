<?php

declare(strict_types=1);

namespace App\Domains\Advisor\Outreach\Services\Pipeline;

use App\Domains\Advisor\Outreach\Models\Company;
use App\Domains\Advisor\Outreach\Services\AuditLogger;
use App\Domains\Advisor\Outreach\Services\Sanctions\SanctionsDataset;
use App\Domains\Advisor\Outreach\Services\Sanctions\SanctionsIndex;
use App\Domains\Advisor\Outreach\Services\Sanctions\SanctionsMatcher;
use App\Domains\Advisor\Outreach\Services\SanctionsService;
use App\Domains\Advisor\Outreach\Support\Actor;
use App\Domains\Advisor\Outreach\Support\RuleViolation;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Automatic sanctions screening (owner decision 2026-10-01), before the facts step: verified leads of the letter
 * tiers that are `unchecked` (PipelineQueries::toScreen) are compared with the OpenSanctions data (SanctionsMatcher).
 *
 * - No candidate: `clear` through SanctionsService::mark as the system, audited (company.sanctions_checked), with
 *   the data's name, date and licence in the source.
 * - A candidate: nothing is marked; POSSIBLE_MATCH is audited with the candidates for a person to decide in the
 *   company card. The server never sets `hit`.
 * - No data, or data older than max_age_days: nothing is screened (`stopped` says why).
 */
final class SanctionsStep
{
    public const POSSIBLE_MATCH = 'company.sanctions_possible_match';

    /** Candidates kept in one audit entry (the total is recorded too). */
    private const AUDITED_CANDIDATES = 10;

    public function __construct(
        private readonly PipelineQueries $queries,
        private readonly SanctionsDataset $dataset,
        private readonly SanctionsMatcher $matcher,
        private readonly SanctionsService $sanctions,
        private readonly AuditLogger $audit,
    ) {}

    /** @return array{clear: int, possible: int, skipped: int, dataset: ?string, stopped: ?string} */
    public function run(int $batch, Carbon $now): array
    {
        $result = ['clear' => 0, 'possible' => 0, 'skipped' => 0, 'dataset' => null, 'stopped' => null];
        if (! (bool) config('outreach.sanctions.enabled')) {
            return ['stopped' => 'disabled'] + $result;
        }
        $index = $this->dataset->usable($now);
        if (! $index instanceof SanctionsIndex) {
            $stopped = $index === 'stale'
                ? 'stale: data of '.($this->dataset->state()['updated_at'] ?? '?').' is older than '.SanctionsDataset::maxAgeDays().' days'
                : 'missing: '.($this->dataset->state()['last_refresh']['detail'] ?? 'no data downloaded yet');
            Log::warning('outreach.sanctions.not_screened', ['reason' => $stopped]);

            return ['stopped' => $stopped] + $result;
        }
        $result['dataset'] = $index->updatedAt();

        $leads = $this->queries->toScreen($index->version())
            ->orderByRaw('icp_score desc nulls last')->orderBy('created_at')->orderBy('id')
            ->limit($batch)->get();
        foreach ($leads as $company) {
            $result[$this->screen($company, $index)]++;
        }

        return $result;
    }

    /**
     * The names of this lead the step screens (CRM name, facts.brand_name, domain label) and the candidates found;
     * also used by outreach:sanctions-preview, so the preview shows exactly what a run would decide.
     *
     * @return array{screened: list<array{kind: string, name: string}>, candidates: list<array<string, mixed>>}
     */
    public function match(Company $company, SanctionsIndex $index): array
    {
        $brand = is_array($company->facts) && is_string($company->facts['brand_name'] ?? null) ? $company->facts['brand_name'] : '';

        return $this->matcher->screen($index, (string) $company->name, $brand, (string) $company->domain);
    }

    /** @return string clear | possible | skipped */
    private function screen(Company $company, SanctionsIndex $index): string
    {
        $outcome = $this->match($company, $index);
        if ($outcome['screened'] === []) {
            return 'skipped'; // nothing to compare (no letters or digits in the names): never cleared unseen
        }

        try {
            return DB::connection('advisor')->transaction(function () use ($company, $index, $outcome): string {
                // A person may have decided since the query: only a lead still `unchecked` is touched.
                $status = Company::query()->whereKey($company->id)->lockForUpdate()->value('sanctions_status');
                if ($status !== 'unchecked') {
                    return 'skipped';
                }
                if ($outcome['candidates'] !== []) {
                    $this->audit->log(Actor::system(), self::POSSIBLE_MATCH, 'company', $company->id, [
                        'dataset' => $index->version(),
                        'dataset_updated_at' => $index->updatedAt(),
                        'screened' => $outcome['screened'],
                        'candidates' => array_slice($outcome['candidates'], 0, self::AUDITED_CANDIDATES),
                        'candidates_total' => count($outcome['candidates']),
                    ]);

                    return 'possible';
                }
                $this->sanctions->mark(Actor::system(), $company->id, 'clear', self::source($index, $outcome['screened']));

                return 'clear';
            });
        } catch (RuleViolation $e) {
            Log::info('outreach.sanctions.skipped', ['company' => $company->id, 'reason' => $e->getMessage()]);

            return 'skipped';
        }
    }

    /** @param  list<array{kind: string, name: string}>  $screened */
    private static function source(SanctionsIndex $index, array $screened): string
    {
        $names = array_values(array_unique(array_column($screened, 'name')));

        return 'OpenSanctions sanctions '.mb_substr($index->updatedAt(), 0, 16).' (opensanctions.org, CC BY-NC 4.0), automatic: '
            .'no match for '.implode(', ', array_map(static fn (string $n): string => '"'.$n.'"', $names));
    }
}
