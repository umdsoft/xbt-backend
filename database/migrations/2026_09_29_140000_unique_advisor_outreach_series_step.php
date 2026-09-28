<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * ADVISOR — OUTREACH: one letter per step of a series. SendGuard and the
 * approval planner look up "the previous step" and assume it is unique;
 * SeriesService guarantees it today, this makes the database guarantee it.
 *
 * Forward-only, idempotent, PostgreSQL only.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (config('database.default') !== 'pgsql') {
            return;
        }

        DB::connection('advisor')->statement(
            'create unique index if not exists outreach_messages_series_step_unique '
            .'on outreach_messages (series_id, sequence_step) where series_id is not null'
        );
    }

    public function down(): void
    {
        if (config('database.default') !== 'pgsql') {
            return;
        }

        DB::connection('advisor')->statement('drop index if exists outreach_messages_series_step_unique');
    }
};
