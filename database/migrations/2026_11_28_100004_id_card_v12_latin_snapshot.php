<?php

declare(strict_types=1);

use App\Domains\Hr\Services\IdCards\UzLatinTransliterator as T;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Guvohnoma v1.2: lotin snapshot (*_lat), imzo/muhr, karta raqami prefiksi, sozlamalar maydonlari.
 * Faqat oldinga: mavjud kartalar backfill qilinadi, card_number `{prefix}-{%05d}` ga o'tkaziladi.
 */
return new class extends Migration
{
    private const CARD_LAT = [
        'snap_last_name_lat', 'snap_first_name_lat', 'snap_middle_name_lat',
        'snap_position_lat', 'snap_department_lat', 'snap_organization_lat',
    ];

    public function up(): void
    {
        if (config('database.default') !== 'pgsql') {
            return;
        }

        $db = Schema::connection('hr');
        $conn = $db->getConnection();

        if (! $db->hasColumn('employee_id_cards', 'snap_organization_lat')) {
            $db->table('employee_id_cards', function (Blueprint $table) {
                foreach (self::CARD_LAT as $column) {
                    $table->string($column)->nullable();
                }
                $table->string('snap_signature_path')->nullable();
                $table->string('snap_seal_path')->nullable();
            });
        }

        if (! $db->hasColumn('id_card_settings', 'card_number_prefix')) {
            $db->table('id_card_settings', function (Blueprint $table) {
                $table->string('card_number_prefix', 8)->default('XVH');
                $table->string('address')->default('Xorazm viloyati, Urganch shahri, H.Olimjon ko‘chasi, 1-uy');
                $table->string('phone', 50)->default('+998 62 222 11 11');
                $table->string('website')->default('www.xorazm.uz');
                $table->string('signature_path')->nullable();
                $table->string('seal_path')->nullable();
            });
        }

        $conn->statement("ALTER TABLE id_card_settings ALTER COLUMN signer_title SET DEFAULT 'HOKIM'");
        // Eski default (kirill) -> yangi lotin default; karta lotin chiqadi.
        $conn->statement("UPDATE id_card_settings SET signer_title = 'HOKIM' WHERE signer_title = 'Ҳоким'");
        $conn->statement("UPDATE employee_id_cards SET snap_signer_title = 'HOKIM' WHERE snap_signer_title = 'Ҳоким'");

        $this->backfillLatin($conn);
        $this->convertCardNumbers($conn);
    }

    private function backfillLatin($conn): void
    {
        $rows = $conn->table('employee_id_cards as c')
            ->leftJoin('employees as e', 'e.id', '=', 'c.employee_id')
            ->whereNull('c.snap_organization_lat')
            ->get([
                'c.id', 'c.snap_last_name', 'c.snap_first_name', 'c.snap_middle_name',
                'c.snap_position', 'c.snap_department', 'c.snap_organization',
                'e.last_name_lat', 'e.first_name_lat', 'e.middle_name_lat',
            ]);

        foreach ($rows as $row) {
            $conn->table('employee_id_cards')->where('id', $row->id)->update([
                'snap_last_name_lat' => $this->pick($row->last_name_lat, $row->snap_last_name),
                'snap_first_name_lat' => $this->pick($row->first_name_lat, $row->snap_first_name),
                'snap_middle_name_lat' => $this->pick($row->middle_name_lat, $row->snap_middle_name),
                'snap_position_lat' => T::transliterate($row->snap_position),
                'snap_department_lat' => T::transliterate($row->snap_department),
                'snap_organization_lat' => T::transliterate($row->snap_organization),
            ]);
        }
    }

    private function pick(?string $lat, ?string $cyr): ?string
    {
        return $lat !== null && trim($lat) !== '' ? $lat : T::transliterate($cyr);
    }

    private function convertCardNumbers($conn): void
    {
        $conn->statement(<<<'SQL'
            UPDATE employee_id_cards c
            SET card_number = COALESCE(
                    (SELECT NULLIF(s.card_number_prefix, '') FROM id_card_settings s WHERE s.hokimlik_id = c.hokimlik_id),
                    'XVH'
                ) || '-' || LPAD(c.card_number::bigint::text, 5, '0')
            WHERE c.card_number ~ '^[0-9]+$'
        SQL);
    }

    public function down(): void
    {
        // Faqat oldinga (raqam formati va lotin snapshot qaytarilmaydi).
    }
};
