<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * ADVISOR — OUTREACH: when a new provider block arrives while a mailbox is
 * still warming up, its level is held for 48 h (owner rule, 2026-10-10;
 * WarmupHold). `warmup_held_at` is when the last hold began: at most one hold
 * per 48 h, and on the hold day and the next one the cap keeps that day's level.
 *
 * Forward-only, idempotent, PostgreSQL only.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (config('database.default') !== 'pgsql' || Schema::connection('advisor')->hasColumn('outreach_senders', 'warmup_held_at')) {
            return;
        }

        Schema::connection('advisor')->table('outreach_senders', function (Blueprint $t) {
            $t->timestampTz('warmup_held_at')->nullable();
        });
    }

    public function down(): void
    {
        // Forward-only: dropping the column would let a held mailbox climb again at once.
    }
};
