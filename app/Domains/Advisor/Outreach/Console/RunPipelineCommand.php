<?php

declare(strict_types=1);

namespace App\Domains\Advisor\Outreach\Console;

use App\Domains\Advisor\Outreach\Services\Pipeline\AiNodeUnavailable;
use App\Domains\Advisor\Outreach\Services\Pipeline\DraftStep;
use App\Domains\Advisor\Outreach\Services\Pipeline\FactsStep;
use App\Domains\Advisor\Outreach\Services\Pipeline\NodeOutageCheck;
use App\Domains\Advisor\Outreach\Services\Pipeline\PipelineHealth;
use App\Domains\Advisor\Outreach\Services\Pipeline\PipelineQueries;
use App\Domains\Advisor\Outreach\Services\Pipeline\PipelineRequest;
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
 *
 * With --requested (every minute) it runs only while a person's «Хат тайёрлаш» request is open (PipelineRequest):
 * the same run, again each minute, until the verified leads have nothing left to draft or a run makes no progress.
 */
final class RunPipelineCommand extends Command
{
    private const LOCK = 'outreach:pipeline';

    public const LOCK_SECONDS = PipelineHealth::RUN_LOCK_SECONDS;

    protected $signature = 'outreach:pipeline
        {--requested : Run only while a «Хат тайёрлаш» request is open; repeats each minute until the verified leads are drafted}';

    protected $description = 'Outreach local-AI pipeline: verify leads, screen sanctions, read company facts, draft letter series (drafts only).';

    public function handle(VerifyStep $verify, SanctionsStep $sanctions, FactsStep $facts, DraftStep $draft, PipelineHealth $health, NodeOutageCheck $outages, PipelineRequest $requests, PipelineQueries $queries): int
    {
        $requested = (bool) $this->option('requested');
        if ($requested && $requests->current() === null) {
            return self::SUCCESS; // nobody asked: the every-minute entry stays silent
        }
        if (! (bool) config('outreach.pipeline.enabled')) {
            if ($requested) {
                $requests->close(PipelineRequest::DISABLED, Carbon::now());
            }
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
        $result = ['outcome' => 'error', 'facts' => [], 'draft' => []]; // an exception escaped the steps
        try {
            $result = $this->runSteps($verify, $sanctions, $facts, $draft, $outages);
        } finally {
            $this->record(fn () => $health->runFinished($result['outcome'], Carbon::now()));
            $lock->release();
            if ($requested) {
                $this->settleRequest($requests, $queries, $result);
            }
        }

        return self::SUCCESS;
    }

    /**
     * After a requested run: go on next minute while letters are still to be drafted and this run moved some lead
     * on; otherwise close the request with its reason. A failure here never masks the run's own outcome.
     *
     * @param  array{outcome: string, facts: array<string, int>, draft: array<string, int>}  $result
     */
    private function settleRequest(PipelineRequest $requests, PipelineQueries $queries, array $result): void
    {
        try {
            $now = Carbon::now();
            $facts = (int) ($result['facts']['ok'] ?? 0) + (int) ($result['facts']['thin'] ?? 0);
            $drafted = (int) ($result['draft']['drafted'] ?? 0) + (int) ($result['draft']['fallback'] ?? 0);
            $requests->progress($facts, $drafted, $now);

            $remaining = [
                'to_facts' => $queries->toFacts()->count(),
                'to_draft' => $queries->toDraft()->count(),
                'waiting_sanctions' => $queries->waitingSanctions()->count(),
                'waiting_template' => $queries->waitingTemplate()->count(),
            ];
            $reason = match (true) {
                $result['outcome'] === 'node_down' => PipelineRequest::NODE_DOWN,
                $result['outcome'] === 'error' => PipelineRequest::STALLED,
                (int) ($result['draft']['limit'] ?? 0) > 0 => PipelineRequest::LIMIT,
                $remaining['to_facts'] + $remaining['to_draft'] === 0 => PipelineRequest::DONE,
                $facts + $drafted === 0 => PipelineRequest::STALLED,
                default => null,
            };
            if ($reason !== null) {
                $requests->close($reason, $now, $remaining);
            }
            $this->line('request: '.($reason ?? 'continues').' '.json_encode($remaining));
        } catch (Throwable $e) {
            report($e);
        }
    }

    /** @return array{outcome: string, facts: array<string, int>, draft: array<string, int>} outcome: ok | node_down */
    private function runSteps(VerifyStep $verify, SanctionsStep $sanctions, FactsStep $facts, DraftStep $draft, NodeOutageCheck $outages): array
    {
        $now = Carbon::now();
        $factCounts = [];
        $draftCounts = [];

        $this->line('verified: '.$verify->run($this->batch('verify', 200)));
        $this->screenSanctions($sanctions, $now);
        try {
            $factCounts = $facts->run($this->batch('facts', 20), $now, $outages);
            $this->line('facts: '.json_encode($factCounts));
            $draftCounts = $draft->run($this->batch('draft', 20), $now, $outages);
            $this->line('draft: '.json_encode($draftCounts));
        } catch (AiNodeUnavailable $e) {
            Log::warning('outreach.pipeline.ai_node_down', ['error' => $e->getMessage()]);
            $this->warn('AI-node unavailable: '.$e->getMessage());

            return ['outcome' => 'node_down', 'facts' => $factCounts, 'draft' => $draftCounts];
        }

        return ['outcome' => 'ok', 'facts' => $factCounts, 'draft' => $draftCounts];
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
