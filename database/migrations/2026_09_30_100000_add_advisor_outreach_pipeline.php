<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * ADVISOR — OUTREACH: the local-AI pipeline
 * (docs/superpowers/specs/2026-09-29-outreach-local-ai-pipeline-design.md §3).
 *
 *   outreach_companies.facts               facts read from the company website (jsonb):
 *                                          {what_they_do, facts[], source_url, fetched_at, model, status}
 *   outreach_companies.pipeline_attempts   failed hook attempts in a row
 *   outreach_companies.pipeline_error      last pipeline problem, shown to a person
 *   outreach_companies.pipeline_parked_at  the pipeline gave up; a person drafts this lead
 *   outreach_messages.drafted_by           local_ai | claude | person (null = before this change)
 *
 * Same conventions as 2026_09_27_100000: PostgreSQL only, forward-only,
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
            if (! $schema->hasColumn('outreach_companies', 'facts')) {
                $t->jsonb('facts')->nullable();
            }
            if (! $schema->hasColumn('outreach_companies', 'pipeline_attempts')) {
                $t->smallInteger('pipeline_attempts')->default(0);
            }
            if (! $schema->hasColumn('outreach_companies', 'pipeline_error')) {
                $t->string('pipeline_error', 300)->nullable();
            }
            if (! $schema->hasColumn('outreach_companies', 'pipeline_parked_at')) {
                $t->timestampTz('pipeline_parked_at')->nullable();
            }
        });

        $schema->table('outreach_messages', function (Blueprint $t) use ($schema) {
            if (! $schema->hasColumn('outreach_messages', 'drafted_by')) {
                $t->string('drafted_by', 10)->nullable();
            }
        });
    }

    public function down(): void
    {
        if (config('database.default') !== 'pgsql') {
            return;
        }

        $schema = Schema::connection('advisor');
        $schema->table('outreach_companies', function (Blueprint $t) {
            $t->dropColumn(['facts', 'pipeline_attempts', 'pipeline_error', 'pipeline_parked_at']);
        });
        $schema->table('outreach_messages', function (Blueprint $t) {
            $t->dropColumn('drafted_by');
        });
    }
};
