<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Credit fields for media: CC BY / BY-SA require indicating changes made to the
 * work (`modifications`), and some sources ask for a specific attribution line.
 * Additive and idempotent.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (config('database.default') !== 'pgsql') {
            return;
        }

        $schema = Schema::connection('it');

        $schema->table('media_assets', function (Blueprint $t) use ($schema): void {
            if (! $schema->hasColumn('media_assets', 'modifications')) {
                $t->string('modifications', 300)->nullable()->after('commons_title');
            }
            if (! $schema->hasColumn('media_assets', 'attribution')) {
                $t->string('attribution', 500)->nullable()->after('modifications');
            }
        });
    }

    public function down(): void
    {
        // Forward-only (shared production database).
    }
};
