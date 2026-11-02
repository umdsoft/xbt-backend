<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * ADVISOR — OUTREACH: foreign-key columns used by the funnel statistics (StatsService
 * correlated EXISTS per company) had no index, so /outreach/stats scanned every message and
 * contact once per company: 68.8 s on prod 2026-11-02 (nginx 504 after 60 s, php-fpm workers
 * held). With these four indexes the same summary takes 1.5 s with identical totals.
 *
 * Forward-only, idempotent (IF NOT EXISTS), PostgreSQL only. The tables are small (≤15k rows),
 * so a plain CREATE INDEX holds its write lock for well under a second.
 */
return new class extends Migration
{
    private const INDEXES = [
        'outreach_messages_contact_id_index' => 'outreach_messages (contact_id)',
        'outreach_contacts_company_id_index' => 'outreach_contacts (company_id)',
        'outreach_replies_message_id_index' => 'outreach_replies (message_id)',
        'outreach_meetings_company_id_index' => 'outreach_meetings (company_id)',
    ];

    public function up(): void
    {
        if (config('database.default') !== 'pgsql') {
            return;
        }

        $db = DB::connection('advisor');
        foreach (self::INDEXES as $name => $target) {
            $db->statement("create index if not exists {$name} on {$target}");
        }
        foreach (['outreach_messages', 'outreach_contacts', 'outreach_replies', 'outreach_meetings'] as $table) {
            $db->statement("analyze {$table}");
        }
    }

    public function down(): void
    {
        // Forward-only: dropping these brings the 60 s statistics timeouts back.
    }
};
