<?php

declare(strict_types=1);

namespace App\Domains\Advisor\Outreach\Services\Pipeline;

use App\Domains\Advisor\Outreach\Services\StageMachine;
use App\Domains\Advisor\Outreach\Support\Actor;
use App\Domains\Advisor\Outreach\Support\RuleViolation;
use App\Domains\Advisor\Outreach\Support\Stage;
use Illuminate\Support\Facades\Log;

/** ① found → verified for leads that have an active, verified-email contact. No AI. */
final class VerifyStep
{
    public function __construct(
        private readonly PipelineQueries $queries,
        private readonly StageMachine $stages,
    ) {}

    public function run(int $batch): int
    {
        $moved = 0;
        foreach ($this->queries->toVerify()->orderBy('created_at')->orderBy('id')->limit($batch)->pluck('id') as $id) {
            try {
                $this->stages->move(Actor::system(), (string) $id, Stage::VERIFIED, 'pipeline_verified');
                $moved++;
            } catch (RuleViolation $e) {
                // Changed between the query and the lock (e.g. the contact unsubscribed): next run decides again.
                Log::info('outreach.pipeline.verify_skipped', ['company' => $id, 'reason' => $e->getMessage()]);
            }
        }

        return $moved;
    }
}
