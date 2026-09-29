<?php

declare(strict_types=1);

namespace App\Domains\Advisor\Outreach\Console;

use App\Domains\Advisor\Outreach\Services\Pipeline\AiNodeUnavailable;
use App\Domains\Advisor\Outreach\Services\Pipeline\DraftStep;
use App\Domains\Advisor\Outreach\Services\Pipeline\FactsStep;
use App\Domains\Advisor\Outreach\Services\Pipeline\VerifyStep;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;

/**
 * One pass of the local-AI pipeline (spec 2026-09-29): verify leads, read
 * company facts, draft letter series. Scheduled every five minutes; inert
 * until OUTREACH_PIPELINE_ENABLED=true. Never approves or sends.
 */
final class RunPipelineCommand extends Command
{
    protected $signature = 'outreach:pipeline';

    protected $description = 'Outreach local-AI pipeline: verify leads, read company facts, draft letter series (drafts only).';

    public function handle(VerifyStep $verify, FactsStep $facts, DraftStep $draft): int
    {
        if (! (bool) config('outreach.pipeline.enabled')) {
            $this->line('Pipeline is off (OUTREACH_PIPELINE_ENABLED).');

            return self::SUCCESS;
        }

        $now = Carbon::now();
        $batch = (array) config('outreach.pipeline.batch', []);

        $this->line('verified: '.$verify->run((int) ($batch['verify'] ?? 200)));
        try {
            $this->line('facts: '.json_encode($facts->run((int) ($batch['facts'] ?? 20), $now)));
            $this->line('draft: '.json_encode($draft->run((int) ($batch['draft'] ?? 20), $now)));
        } catch (AiNodeUnavailable $e) {
            Log::warning('outreach.pipeline.ai_node_down', ['error' => $e->getMessage()]);
            $this->warn('AI-node unavailable: '.$e->getMessage());
        }

        return self::SUCCESS;
    }
}
