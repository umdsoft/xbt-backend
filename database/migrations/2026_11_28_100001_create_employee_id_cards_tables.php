<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Xizmat guvohnomasi (ID card): kartalar, hodisalar jurnali, hokimlik sozlamalari.
 * Karta raqami — PG sequence `employee_id_card_number_seq` (format %06d ilovada).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (config('database.default') !== 'pgsql') {
            return;
        }

        $db = Schema::connection('hr');
        $conn = $db->getConnection();

        $conn->statement('CREATE SEQUENCE IF NOT EXISTS employee_id_card_number_seq START 1');

        if (! $db->hasTable('employee_id_cards')) {
            $db->create('employee_id_cards', function (Blueprint $table) {
                $table->uuid('id')->primary();
                $table->foreignUuid('hokimlik_id')->constrained('departments')->restrictOnDelete();
                $table->foreignUuid('employee_id')->constrained('employees')->restrictOnDelete();
                $table->string('card_number')->unique();
                $table->date('issued_at');
                $table->date('expires_at');
                $table->string('status')->default('active');   // active | revoked | lost
                $table->timestamp('revoked_at')->nullable();
                $table->string('revoke_reason', 500)->nullable();
                $table->string('verify_token', 43)->unique();
                $table->string('snap_last_name');
                $table->string('snap_first_name');
                $table->string('snap_middle_name')->nullable();
                $table->string('snap_position')->nullable();
                $table->string('snap_department')->nullable();
                $table->string('snap_organization');
                $table->uuid('issued_by')->nullable();
                $table->unsignedInteger('printed_count')->default(0);
                $table->timestamp('last_printed_at')->nullable();
                $table->timestamps();

                $table->index(['hokimlik_id', 'status']);
                $table->index('employee_id');
            });

            $conn->statement("ALTER TABLE employee_id_cards ADD CONSTRAINT employee_id_cards_status_check CHECK (status IN ('active','revoked','lost'))");
            // Bitta xodimda bitta faol karta.
            $conn->statement("CREATE UNIQUE INDEX employee_id_cards_one_active_per_employee ON employee_id_cards (employee_id) WHERE status = 'active'");
        }

        if (! $db->hasTable('employee_id_card_events')) {
            $db->create('employee_id_card_events', function (Blueprint $table) {
                $table->uuid('id')->primary();
                $table->foreignUuid('card_id')->constrained('employee_id_cards')->cascadeOnDelete();
                $table->string('action');                        // issued | printed | revoked | reissued
                $table->uuid('user_id')->nullable();
                $table->string('note', 500)->nullable();
                $table->timestamp('created_at')->useCurrent();

                $table->index(['card_id', 'created_at']);
            });
        }

        if (! $db->hasTable('id_card_settings')) {
            $db->create('id_card_settings', function (Blueprint $table) {
                $table->uuid('id')->primary();
                $table->foreignUuid('hokimlik_id')->unique()->constrained('departments')->cascadeOnDelete();
                $table->string('organization_title')->nullable();
                $table->string('signer_title')->default('Ҳоким');
                $table->string('signer_name')->default('');
                $table->unsignedSmallInteger('validity_years')->default(3);
                $table->string('logo_path')->nullable();
                $table->timestamps();
            });
        }
    }

    public function down(): void
    {
        $db = Schema::connection('hr');
        $db->dropIfExists('employee_id_card_events');
        $db->dropIfExists('employee_id_cards');
        $db->dropIfExists('id_card_settings');
        $db->getConnection()->statement('DROP SEQUENCE IF EXISTS employee_id_card_number_seq');
    }
};
