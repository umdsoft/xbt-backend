<?php

declare(strict_types=1);

namespace App\Domains\Advisor\Outreach\Console;

use App\Domains\Advisor\Outreach\Services\Pipeline\SanctionsStep;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

/**
 * Moves every verified lead the automatic screening flagged as a possible sanctions match, and that nobody decided
 * yet, from «Текширилди» to «Санкция кўриги» (owner decision 2026-10-03). The pipeline's sanctions step does the
 * same at each run; this runs it now, e.g. for the leads flagged before the stage existed. `--dry-run` prints the
 * count and changes nothing. Never marks sanctions, drafts or sends.
 */
final class SanctionsHoldCommand extends Command
{
    protected $signature = 'outreach:sanctions-hold
        {--dry-run : Only print how many leads would move}';

    protected $description = 'Outreach: move verified leads with an undecided possible sanctions match to «Санкция кўриги».';

    public function handle(SanctionsStep $sanctions): int
    {
        if ((bool) $this->option('dry-run')) {
            $this->line('Dry run, nothing is changed. '.$sanctions->holdFlagged(dryRun: true).' leads would move to sanctions_review.');

            return self::SUCCESS;
        }

        $moved = $sanctions->holdFlagged();
        $this->line("Moved {$moved} ".($moved === 1 ? 'lead' : 'leads').' to sanctions_review.');
        Log::info('outreach.sanctions.held', ['moved' => $moved]);

        return self::SUCCESS;
    }
}
