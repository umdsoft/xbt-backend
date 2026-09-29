<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * ADVISOR — OUTREACH: rotation and error counting of failing leads in the local-AI pipeline
 * (final review I2 and final-fix brief 2 of docs/superpowers/specs/2026-09-29-outreach-local-ai-pipeline-design.md).
 *
 *   outreach_companies.pipeline_tried_at  when a pipeline step last failed on this lead (an error, a node failure
 *                                         of this lead, an unreachable site or a rejected sentence); such leads
 *                                         are taken after the leads no step failed on, the longest-waiting first,
 *                                         so one failing lead never blocks a run. Cleared when a step completes
 *                                         the lead or a person retries it.
 *   outreach_companies.pipeline_errors    errors of this lead (an exception, a node failure of this lead, an
 *                                         unreachable site); the lead is parked at 3. Rejected sentences keep
 *                                         counting in pipeline_attempts.
 *
 * Same conventions as 2026_09_29_100000: PostgreSQL only, forward-only,
 * idempotent (existing columns are left untouched).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (config('database.default') !== 'pgsql') {
            return;
        }

        $schema = Schema::connection('advisor');

        $schema->table('outreach_companies', function (Blueprint $t) use ($schema) {
            if (! $schema->hasColumn('outreach_companies', 'pipeline_tried_at')) {
                $t->timestampTz('pipeline_tried_at')->nullable();
            }
            if (! $schema->hasColumn('outreach_companies', 'pipeline_errors')) {
                $t->smallInteger('pipeline_errors')->default(0);
            }
        });
    }

    public function down(): void
    {
        if (config('database.default') !== 'pgsql') {
            return;
        }

        Schema::connection('advisor')->table('outreach_companies', function (Blueprint $t) {
            $t->dropColumn(['pipeline_tried_at', 'pipeline_errors']);
        });
    }
};
