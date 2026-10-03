<?php

declare(strict_types=1);

namespace App\Domains\Advisor\Outreach\Services\Pipeline;

use App\Domains\Advisor\Outreach\Models\AuditEntry;
use App\Domains\Advisor\Outreach\Models\Company;
use App\Domains\Advisor\Outreach\Services\AuditLogger;
use App\Domains\Advisor\Outreach\Services\Sanctions\SanctionsDataset;
use App\Domains\Advisor\Outreach\Services\Sanctions\SanctionsIndex;
use App\Domains\Advisor\Outreach\Services\Sanctions\SanctionsMatcher;
use App\Domains\Advisor\Outreach\Services\Sanctions\SanctionsNames;
use App\Domains\Advisor\Outreach\Services\SanctionsService;
use App\Domains\Advisor\Outreach\Services\StageMachine;
use App\Domains\Advisor\Outreach\Support\Actor;
use App\Domains\Advisor\Outreach\Support\RuleViolation;
use App\Domains\Advisor\Outreach\Support\Stage;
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
 *   company card, and the lead moves from «Текширилди» to «Санкция кўриги» (Stage::SANCTIONS_REVIEW, owner
 *   decision 2026-10-03) so it does not fill the verified column meanwhile. The server never sets `hit`.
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
        private readonly StageMachine $stages,
    ) {}

    /** @return array{clear: int, possible: int, skipped: int, held: int, dataset: ?string, stopped: ?string} */
    public function run(int $batch, Carbon $now): array
    {
        $result = ['clear' => 0, 'possible' => 0, 'skipped' => 0, 'held' => 0, 'dataset' => null, 'stopped' => null];
        if (! (bool) config('outreach.sanctions.enabled')) {
            return ['stopped' => 'disabled'] + $result;
        }
        // Flagged leads still in «Текширилди» (flagged before the stage existed, or reopened since) go to review first.
        $result['held'] = $this->holdFlagged();
        $index = SanctionsNames::available() ? $this->dataset->usable($now) : 'unavailable';
        if (! $index instanceof SanctionsIndex) {
            $stopped = match ($index) {
                'stale' => 'stale: data of '.($this->dataset->state()['updated_at'] ?? '?').' is older than '.SanctionsDataset::maxAgeDays().' days',
                'unavailable' => 'unavailable: the PHP intl extension (Normalizer) is missing, names cannot be folded',
                default => 'missing: '.($this->dataset->state()['last_refresh']['detail'] ?? 'no data downloaded yet'),
            };
            Log::warning('outreach.sanctions.not_screened', ['reason' => $stopped]);

            return ['stopped' => $stopped] + $result;
        }
        $result['dataset'] = $index->updatedAt();

        // Ids only: each lead is read and decided under its row lock (screen()).
        $ids = $this->queries->toScreen($index->version())
            ->orderByRaw('icp_score desc nulls last')->orderBy('created_at')->orderBy('id')
            ->limit($batch)->pluck('id');
        foreach ($ids as $id) {
            $result[$this->screen((string) $id, $index)]++;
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

    /**
     * Verified leads with a possible match recorded and no decision yet (`unchecked`) that are still in
     * «Текширилди»: moved to «Санкция кўриги», each under its row lock. Also outreach:sanctions-hold.
     *
     * @return int leads moved (with $dryRun: leads that would move)
     */
    public function holdFlagged(bool $dryRun = false): int
    {
        $flagged = Company::query()->where('stage', Stage::VERIFIED)->where('sanctions_status', 'unchecked')
            ->whereExists(fn ($audit) => $audit->from('outreach_audit_log as flagged')
                ->where('flagged.entity', 'company')
                ->whereRaw('flagged.entity_id = outreach_companies.id::text')
                ->where('flagged.action', self::POSSIBLE_MATCH));
        if ($dryRun) {
            return $flagged->count();
        }

        $moved = 0;
        foreach ($flagged->orderBy('id')->pluck('id') as $id) {
            $moved += DB::connection('advisor')->transaction(function () use ($id): int {
                $company = Company::query()->whereKey($id)->lockForUpdate()->first();

                return $company !== null && $this->hold($company) ? 1 : 0;
            });
        }

        return $moved;
    }

    /** Moves a locked, still undecided verified lead to «Санкция кўриги»; any other lead stays where it is. */
    private function hold(Company $company): bool
    {
        if ($company->stage !== Stage::VERIFIED || $company->sanctions_status !== 'unchecked') {
            return false;
        }
        $this->stages->apply(Actor::system(), $company, Stage::SANCTIONS_REVIEW, 'sanctions_possible_match');

        return true;
    }

    /** A possible match was ever recorded for the lead: it is never cleared automatically again (review I2). */
    public static function everFlagged(string $companyId): bool
    {
        return AuditEntry::query()->where('entity', 'company')->where('entity_id', $companyId)
            ->where('action', self::POSSIBLE_MATCH)->exists();
    }

    /**
     * Read, matched and decided under the lead's row lock, so a name, brand or decision changed since the selection
     * counts (review I3). A lead ever flagged gets a new possible-match record for this version, with the
     * candidates found now (none: `held`), and is never cleared.
     *
     * @return string clear | possible | skipped
     */
    private function screen(string $id, SanctionsIndex $index): string
    {
        try {
            return DB::connection('advisor')->transaction(function () use ($id, $index): string {
                $company = Company::query()->whereKey($id)->lockForUpdate()->first();
                if ($company === null || $company->sanctions_status !== 'unchecked') {
                    return 'skipped'; // a person decided meanwhile
                }
                $outcome = $this->match($company, $index);
                if ($outcome['screened'] === []) {
                    Log::warning('outreach.sanctions.skipped', ['company' => $id, 'reason' => 'no letters or digits in its names']);

                    return 'skipped'; // nothing to compare: never cleared unseen
                }
                if ($outcome['candidates'] !== [] || self::everFlagged($id)) {
                    $this->audit->log(Actor::system(), self::POSSIBLE_MATCH, 'company', $id, [
                        'dataset' => $index->version(),
                        'dataset_updated_at' => $index->updatedAt(),
                        'screened' => $outcome['screened'],
                        'candidates' => array_slice($outcome['candidates'], 0, self::AUDITED_CANDIDATES),
                        'candidates_total' => count($outcome['candidates']),
                        'held' => $outcome['candidates'] === [] ? 'an earlier possible match: never cleared automatically, a person decides' : null,
                    ]);
                    $this->hold($company);

                    return 'possible';
                }
                $this->sanctions->mark(Actor::system(), $id, 'clear', self::source($index, $outcome['screened']), [
                    'screened' => $outcome['screened'], 'dataset' => $index->version(),
                ]);

                return 'clear';
            });
        } catch (RuleViolation $e) {
            Log::warning('outreach.sanctions.skipped', ['company' => $id, 'reason' => $e->getMessage()]);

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
