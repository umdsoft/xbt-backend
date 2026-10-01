<?php

declare(strict_types=1);

namespace App\Domains\Advisor\Outreach\Console;

use App\Domains\Advisor\Outreach\Models\Company;
use App\Domains\Advisor\Outreach\Services\Pipeline\PipelineQueries;
use App\Domains\Advisor\Outreach\Services\Pipeline\SanctionsStep;
use App\Domains\Advisor\Outreach\Services\Sanctions\SanctionsDataset;
use App\Domains\Advisor\Outreach\Services\Sanctions\SanctionsIndex;
use App\Domains\Advisor\Outreach\Support\Stage;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;

/**
 * Dry run of the automatic sanctions screening: what the pipeline's SanctionsStep would decide for the leads it
 * would take now (or, with --all, for every verified lead), with the possible matches listed. Writes nothing to any
 * lead or to the audit log; works while OUTREACH_SANCTIONS_ENABLED=false, so the result can be checked before the
 * step is turned on. Downloads the OpenSanctions data first if none is stored yet.
 */
final class SanctionsPreviewCommand extends Command
{
    private const SHOWN_CANDIDATES = 3;

    protected $signature = 'outreach:sanctions-preview
        {--all : Every verified lead, whatever its sanctions status, tier or facts}';

    protected $description = 'Outreach: dry run of the automatic sanctions screening (lists possible matches, writes nothing).';

    public function handle(SanctionsDataset $dataset, PipelineQueries $queries, SanctionsStep $step): int
    {
        $index = $dataset->usable(Carbon::now());
        if (! $index instanceof SanctionsIndex) {
            $this->error("No usable sanctions data ({$index}): ".($dataset->state()['last_refresh']['detail'] ?? 'nothing downloaded yet'));

            return self::FAILURE;
        }

        $leads = ($this->option('all') ? Company::query()->where('stage', Stage::VERIFIED) : $queries->toScreen($index->version()))
            ->orderBy('name')->get();
        $possible = [];
        foreach ($leads as $company) {
            $outcome = $step->match($company, $index);
            if ($outcome['candidates'] !== [] || $outcome['screened'] === []) {
                $possible[] = [$company, $outcome];
            }
        }

        $this->line("OpenSanctions sanctions {$index->updatedAt()} (version {$index->version()}, {$index->entityCount()} entities).");
        $this->line(count($leads).' leads: '.(count($leads) - count($possible)).' clear, '.count($possible).' possible match (nothing written).');
        foreach ($possible as [$company, $outcome]) {
            $this->line('  '.$company->name.' ('.$company->domain.'): '.$this->describe($outcome['candidates']));
        }

        return self::SUCCESS;
    }

    /** @param  list<array<string, mixed>>  $candidates */
    private function describe(array $candidates): string
    {
        if ($candidates === []) {
            return 'no name to compare';
        }
        $shown = array_map(static fn (array $c): string => sprintf(
            '%s [%s] via %s/%s "%s" (%s)', $c['name'], $c['entity_id'], $c['screened'], $c['rule'], $c['matched_name'], implode(',', $c['countries']),
        ), array_slice($candidates, 0, self::SHOWN_CANDIDATES));
        $more = count($candidates) - count($shown);

        return implode('; ', $shown).($more > 0 ? "; +{$more} more" : '');
    }
}
