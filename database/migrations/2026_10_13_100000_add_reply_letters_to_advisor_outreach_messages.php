<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * ADVISOR — OUTREACH: reply letters («Жавоб хатлари», owner design 2026-10-13).
 *
 * A personal answer to a person's reply is an outreach_messages row like any letter (so the send worker, send log,
 * Sent copy, inbound anchoring by Message-ID and the thread view all work unchanged), marked apart from the cold
 * sequence:
 *   letter_kind  'sequence' (steps 1-3 of a series, the default for every existing row) | 'reply'
 *   reply_id     the inbound outreach_replies row it answers (reply letters only)
 *
 * One live answer per reply: a draft is replaced in place (its earlier text stays in the audit trail); a cancelled,
 * rejected or failed one leaves room for a new draft.
 *
 * Additive, idempotent, PostgreSQL only.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (config('database.default') !== 'pgsql') {
            return;
        }

        $schema = Schema::connection('advisor');
        $schema->table('outreach_messages', function (Blueprint $t) use ($schema) {
            if (! $schema->hasColumn('outreach_messages', 'letter_kind')) {
                $t->string('letter_kind', 12)->default('sequence');
            }
            if (! $schema->hasColumn('outreach_messages', 'reply_id')) {
                $t->foreignUuid('reply_id')->nullable()->constrained('outreach_replies')->restrictOnDelete();
            }
        });

        $db = DB::connection('advisor');
        $db->statement('create index if not exists outreach_messages_letter_kind_status on outreach_messages (letter_kind, status)');
        $db->statement(
            'create unique index if not exists outreach_messages_reply_live_unique on outreach_messages (reply_id) '
            ."where reply_id is not null and status not in ('cancelled', 'rejected', 'failed')"
        );
    }

    public function down(): void
    {
        if (config('database.default') !== 'pgsql') {
            return;
        }

        $db = DB::connection('advisor');
        $db->statement('drop index if exists outreach_messages_reply_live_unique');
        $db->statement('drop index if exists outreach_messages_letter_kind_status');
        Schema::connection('advisor')->table('outreach_messages', function (Blueprint $t) {
            $t->dropConstrainedForeignId('reply_id');
            $t->dropColumn('letter_kind');
        });
    }
};
