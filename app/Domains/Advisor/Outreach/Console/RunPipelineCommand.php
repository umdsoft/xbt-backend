<?php

declare(strict_types=1);

namespace App\Domains\Advisor\Outreach\Console;

use App\Domains\Advisor\Outreach\Services\Pipeline\AiNodeUnavailable;
use App\Domains\Advisor\Outreach\Services\Pipeline\DraftStep;
use App\Domains\Advisor\Outreach\Services\Pipeline\FactsStep;
use App\Domains\Advisor\Outreach\Services\Pipeline\VerifyStep;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/**
 * One pass of the local-AI pipeline (spec 2026-09-29): verify leads, read
 * company facts, draft letter series. Scheduled every five minutes; inert
 * until OUTREACH_PIPELINE_ENABLED=true. Never approves or sends.
 *
 * Only one run at a time, also when started by hand next to the scheduler:
 * the cache lock outlives a slow node (a batch of node calls can take long).
 */
final class RunPipelineCommand extends Command
{
    private const LOCK = 'outreach:pipeline';

    private const LOCK_SECONDS = 3 * 3600;

    protected $signature = 'outreach:pipeline';

    protected $description = 'Outreach local-AI pipeline: verify leads, read company facts, draft letter series (drafts only).';

    public function handle(VerifyStep $verify, FactsStep $facts, DraftStep $draft): int
    {
        if (! (bool) config('outreach.pipeline.enabled')) {
            $this->line('Pipeline is off (OUTREACH_PIPELINE_ENABLED).');

            return self::SUCCESS;
        }

        $lock = Cache::lock(self::LOCK, self::LOCK_SECONDS);
        if (! $lock->get()) {
            $this->line('Another pipeline run is in progress.');

            return self::SUCCESS;
        }

        try {
            $this->runSteps($verify, $facts, $draft);
        } finally {
            $lock->release();
        }

        return self::SUCCESS;
    }

    private function runSteps(VerifyStep $verify, FactsStep $facts, DraftStep $draft): void
    {
        $now = Carbon::now();

        $this->line('verified: '.$verify->run($this->batch('verify', 200)));
        try {
            $this->line('facts: '.json_encode($facts->run($this->batch('facts', 20), $now)));
            $this->line('draft: '.json_encode($draft->run($this->batch('draft', 20), $now)));
        } catch (AiNodeUnavailable $e) {
            Log::warning('outreach.pipeline.ai_node_down', ['error' => $e->getMessage()]);
            $this->warn('AI-node unavailable: '.$e->getMessage());
        }
    }

    /** A batch below one would select nothing (0) or everything (negative): at least one lead. */
    private function batch(string $step, int $default): int
    {
        return max(1, (int) (((array) config('outreach.pipeline.batch', []))[$step] ?? $default));
    }
}
