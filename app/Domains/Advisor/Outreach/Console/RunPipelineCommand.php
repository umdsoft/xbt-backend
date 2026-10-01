<?php

declare(strict_types=1);

namespace App\Domains\Advisor\Outreach\Console;

use App\Domains\Advisor\Outreach\Services\Pipeline\AiNodeUnavailable;
use App\Domains\Advisor\Outreach\Services\Pipeline\DraftStep;
use App\Domains\Advisor\Outreach\Services\Pipeline\FactsStep;
use App\Domains\Advisor\Outreach\Services\Pipeline\NodeOutageCheck;
use App\Domains\Advisor\Outreach\Services\Pipeline\PipelineHealth;
use App\Domains\Advisor\Outreach\Services\Pipeline\SanctionsStep;
use App\Domains\Advisor\Outreach\Services\Pipeline\VerifyStep;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * One pass of the local-AI pipeline (spec 2026-09-29): verify leads, screen
 * sanctions (owner decision 2026-10-01: clear only, never hit), read company
 * facts, draft letter series. Scheduled every 2 hours (PipelineSchedule);
 * inert until OUTREACH_PIPELINE_ENABLED=true. Never approves or sends.
 *
 * Only one run at a time, also when started by hand next to the scheduler:
 * the cache lock outlives the longest realistic run, so a killed run blocks
 * the next ones for at most that long. Each run records its start, finish and
 * outcome in PipelineHealth, a run that could not take the lock its time; the
 * Sending page flags a pipeline that stopped running (PipelineStatus).
 */
final class RunPipelineCommand extends Command
{
    private const LOCK = 'outreach:pipeline';

    public const LOCK_SECONDS = PipelineHealth::RUN_LOCK_SECONDS;

    protected $signature = 'outreach:pipeline';

    protected $description = 'Outreach local-AI pipeline: verify leads, screen sanctions, read company facts, draft letter series (drafts only).';

    public function handle(VerifyStep $verify, SanctionsStep $sanctions, FactsStep $facts, DraftStep $draft, PipelineHealth $health, NodeOutageCheck $outages): int
    {
        if (! (bool) config('outreach.pipeline.enabled')) {
            $this->line('Pipeline is off (OUTREACH_PIPELINE_ENABLED).');

            return self::SUCCESS;
        }

        $lock = Cache::lock(self::LOCK, self::LOCK_SECONDS);
        if (! $lock->get()) {
            $this->record(fn () => $health->runSkipped(Carbon::now()));
            $this->line('Another pipeline run is in progress.');

            return self::SUCCESS;
        }

        $this->record(fn () => $health->runStarted(Carbon::now()));
        $outcome = 'error'; // an exception escaped the steps
        try {
            $outcome = $this->runSteps($verify, $sanctions, $facts, $draft, $outages);
        } finally {
            $this->record(fn () => $health->runFinished($outcome, Carbon::now()));
            $lock->release();
        }

        return self::SUCCESS;
    }

    /** @return string the outcome: ok | node_down */
    private function runSteps(VerifyStep $verify, SanctionsStep $sanctions, FactsStep $facts, DraftStep $draft, NodeOutageCheck $outages): string
    {
        $now = Carbon::now();

        $this->line('verified: '.$verify->run($this->batch('verify', 200)));
        $this->screenSanctions($sanctions, $now);
        try {
            $this->line('facts: '.json_encode($facts->run($this->batch('facts', 20), $now, $outages)));
            $this->line('draft: '.json_encode($draft->run($this->batch('draft', 20), $now, $outages)));
        } catch (AiNodeUnavailable $e) {
            Log::warning('outreach.pipeline.ai_node_down', ['error' => $e->getMessage()]);
            $this->warn('AI-node unavailable: '.$e->getMessage());

            return 'node_down';
        }

        return 'ok';
    }

    /**
     * Needs no AI-node, so it runs before the node steps. Its own failure (a bug, an unwritable data directory) is
     * reported and the run goes on: unscreened leads simply stay `unchecked`, which blocks nothing but their letters.
     */
    private function screenSanctions(SanctionsStep $sanctions, Carbon $now): void
    {
        try {
            $this->line('sanctions: '.json_encode($sanctions->run(max(1, (int) config('outreach.sanctions.batch', 500)), $now), JSON_UNESCAPED_UNICODE));
        } catch (Throwable $e) {
            report($e);
            $this->warn('sanctions: failed: '.$e->getMessage());
        }
    }

    /** The run record is a side record: failing to write it must not stop or mask the run. */
    private function record(callable $write): void
    {
        try {
            $write();
        } catch (Throwable $e) {
            report($e);
        }
    }

    /** A batch below one would select nothing (0) or everything (negative): at least one lead. */
    private function batch(string $step, int $default): int
    {
        return max(1, (int) (((array) config('outreach.pipeline.batch', []))[$step] ?? $default));
    }
}
