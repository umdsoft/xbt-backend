<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * ADVISOR — OUTREACH: a mailbox's warm-up starts with its first LIVE letter,
 * not on the day the row was added (docs/outreach/PLAN-send.md §8).
 * `warmup_started_on` stays empty until then; LetterSender fills it in.
 *
 * Forward-only, idempotent (dropping NOT NULL twice is harmless), PostgreSQL only.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (config('database.default') !== 'pgsql') {
            return;
        }

        Schema::connection('advisor')->table('outreach_senders', function (Blueprint $t) {
            $t->date('warmup_started_on')->nullable()->change();
        });
    }

    public function down(): void
    {
        // Forward-only: rows added after this migration may hold NULL.
    }
};
