<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Guvohnoma v1.1: imzolovchi snapshot'i (karta berilgan paytdagi sozlamadan).
 * Mavjud kartalar joriy hokimlik sozlamasidan (yoki default'dan) to'ldiriladi.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (config('database.default') !== 'pgsql') {
            return;
        }

        $db = Schema::connection('hr');

        if (! $db->hasColumn('employee_id_cards', 'snap_signer_title')) {
            $db->table('employee_id_cards', function (Blueprint $table) {
                $table->string('snap_signer_title')->nullable();
                $table->string('snap_signer_name')->nullable();
            });
        }

        $db->getConnection()->statement(<<<'SQL'
            UPDATE employee_id_cards c
            SET snap_signer_title = COALESCE(NULLIF(s.signer_title, ''), 'Ҳоким'),
                snap_signer_name = COALESCE(s.signer_name, '')
            FROM (SELECT c2.id, st.signer_title, st.signer_name
                  FROM employee_id_cards c2
                  LEFT JOIN id_card_settings st ON st.hokimlik_id = c2.hokimlik_id) s
            WHERE c.id = s.id AND c.snap_signer_title IS NULL
        SQL);
    }

    public function down(): void
    {
        $db = Schema::connection('hr');
        if ($db->hasColumn('employee_id_cards', 'snap_signer_title')) {
            $db->table('employee_id_cards', fn (Blueprint $t) => $t->dropColumn(['snap_signer_title', 'snap_signer_name']));
        }
    }
};
