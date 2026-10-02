<?php

declare(strict_types=1);

namespace App\Domains\Advisor\Outreach\Console;

use App\Domains\Advisor\Outreach\Services\BlockedCountriesArchive;
use App\Domains\Advisor\Outreach\Support\BlockedCountries;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

/**
 * Moves every open lead of a blocked country (outreach.blocked_countries, default RU,BY) to closed_restricted and
 * stops its series (BlockedCountriesArchive). Scheduled daily at 01:10 Asia/Tashkent (routes/console.php), so a lead
 * whose country is changed later, or a newly blocked country, is caught too. `--dry-run` prints the counts per
 * country and stage and changes nothing. Never drafts, approves or sends.
 */
final class ArchiveBlockedCountriesCommand extends Command
{
    protected $signature = 'outreach:archive-blocked-countries
        {--dry-run : Only print how many leads per country and stage would be archived}';

    protected $description = 'Outreach: archive the open leads of blocked countries (closed_restricted) and stop their series.';

    public function handle(BlockedCountriesArchive $archive): int
    {
        $blocked = BlockedCountries::all();
        if ($blocked === []) {
            $this->line('No country is blocked (OUTREACH_BLOCKED_COUNTRIES).');

            return self::SUCCESS;
        }

        $counts = $archive->counts();
        $total = array_sum(array_map('array_sum', $counts));
        $dryRun = (bool) $this->option('dry-run');
        $this->line(($dryRun ? 'Dry run, nothing is changed. ' : '').'Blocked countries: '.implode(', ', $blocked).'.');
        foreach ($counts as $country => $stages) {
            foreach ($stages as $stage => $leads) {
                $this->line("  {$country} {$stage}: {$leads}");
            }
        }

        if ($dryRun) {
            $this->line("{$total} ".($total === 1 ? 'lead' : 'leads').' would move to closed_restricted.');

            return self::SUCCESS;
        }

        $result = $archive->archive();
        $this->line("Archived {$result['archived']} ".($result['archived'] === 1 ? 'lead' : 'leads')
            ." (closed_restricted), cancelled {$result['cancelled']} unsent ".($result['cancelled'] === 1 ? 'letter' : 'letters')
            .", skipped {$result['skipped']}.");
        Log::info('outreach.blocked_countries.archived', $result + ['countries' => $blocked, 'before' => $counts]);

        return self::SUCCESS;
    }
}
