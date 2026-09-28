<?php

declare(strict_types=1);

use App\Domains\Advisor\Outreach\Services\CountryService;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * ADVISOR — OUTREACH: one standard name per country code (Uzbek Cyrillic from
 * ICU, like the UI) instead of whatever the caller typed, so statistics and
 * screens never show "Turkey" and "Türkiye" side by side. New and updated
 * rows get the same name from CountryService.
 *
 * Forward-only, idempotent, PostgreSQL only. The previous names stay in the
 * audit log (country.created payloads).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (config('database.default') !== 'pgsql') {
            return;
        }

        $table = DB::connection('advisor')->table('outreach_countries');
        foreach ($table->clone()->pluck('name', 'code') as $code => $name) {
            $standard = CountryService::displayName((string) $code);
            if ($standard !== null && $standard !== $name) {
                $table->clone()->where('code', $code)->update(['name' => $standard]);
            }
        }
    }

    public function down(): void
    {
        // Forward-only: the standard names are correct for every code.
    }
};
