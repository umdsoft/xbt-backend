<?php

declare(strict_types=1);

namespace App\Domains\Advisor\Outreach\Console;

use App\Domains\Advisor\Outreach\Services\Sanctions\SanctionsDataset;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;

/**
 * Daily refresh of the OpenSanctions "sanctions" data the pipeline screens leads against (owner decision
 * 2026-10-01). Scheduled at 03:00 Asia/Tashkent (routes/console.php); does nothing when
 * OUTREACH_SANCTIONS_ENABLED=false. Downloads only a new version, at most once a day, and uses it only when its
 * checks pass (SanctionsRelease). `--accept-drop`: a person checked a new version with more than 10% fewer entities
 * or names (e.g. a list was really withdrawn) and accepts it for this run.
 */
final class SanctionsRefreshCommand extends Command
{
    protected $signature = 'outreach:sanctions-refresh
        {--accept-drop : Accept a new version with more than 10% fewer entities or names, after checking it}';

    protected $description = 'Outreach: download the OpenSanctions sanctions data for the automatic screening when a new version is out.';

    public function handle(SanctionsDataset $dataset): int
    {
        if (! (bool) config('outreach.sanctions.enabled')) {
            $this->line('Sanctions screening is off (OUTREACH_SANCTIONS_ENABLED).');

            return self::SUCCESS;
        }

        $result = $dataset->refresh(Carbon::now(), (bool) $this->option('accept-drop'));
        $line = "Sanctions data {$result['outcome']}: {$result['detail']}";
        $result['outcome'] === 'failed' ? $this->error($line) : $this->line($line);

        return $result['outcome'] === 'failed' ? self::FAILURE : self::SUCCESS;
    }
}
