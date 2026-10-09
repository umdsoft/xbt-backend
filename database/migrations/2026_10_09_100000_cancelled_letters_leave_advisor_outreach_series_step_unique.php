<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * ADVISOR — OUTREACH: one LIVE letter per step of a series. A cancelled letter stays in the series as history
 * (outreach:reconcile-undelivered, 2026-10-09: a follow-up that never left the mail server is cancelled and a new
 * draft of the same step continues the same series, so the follow-up still threads under the delivered first letter).
 * Two live letters of one step are still refused by the database.
 *
 * The new index is created before the old one is dropped, so the step is never unguarded. Forward-only in effect,
 * idempotent, PostgreSQL only.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (config('database.default') !== 'pgsql') {
            return;
        }

        $db = DB::connection('advisor');
        $db->statement(
            'create unique index if not exists outreach_messages_series_step_live_unique '
            ."on outreach_messages (series_id, sequence_step) where series_id is not null and status <> 'cancelled'"
        );
        $db->statement('drop index if exists outreach_messages_series_step_unique');
    }

    public function down(): void
    {
        if (config('database.default') !== 'pgsql') {
            return;
        }

        // Fails while a series holds a cancelled copy of a step next to a live one: that history is kept on purpose.
        $db = DB::connection('advisor');
        $db->statement(
            'create unique index if not exists outreach_messages_series_step_unique '
            .'on outreach_messages (series_id, sequence_step) where series_id is not null'
        );
        $db->statement('drop index if exists outreach_messages_series_step_live_unique');
    }
};
