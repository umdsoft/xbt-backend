<?php

declare(strict_types=1);

namespace App\Domains\Hr\Http\Controllers\Api\IdCards;

use App\Domains\Hr\Models\Employee;
use App\Domains\Hr\Models\IdCard;
use App\Domains\Hr\Services\IdCards\UzLatinTransliterator;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/**
 * OCHIQ tekshirish (auth/tenant kontekstsiz). QR kod bosilganda ishlaydi.
 * Tenant global scope ANIQ chetlab o'tiladi (withoutGlobalScopes) — aks holda
 * HTTP kontekstida tenant bo'lmagani uchun fail-closed bo'lib hamma narsa 404 bo'lardi.
 * PINFL / pasport / tug'ilgan sana HECH QACHON qaytarilmaydi.
 */
class IdCardVerifyController extends Controller
{
    private const TOKEN_PATTERN = '/^[A-Za-z0-9_-]{43}$/';

    public function show(string $token): JsonResponse
    {
        [$card, $employee] = $this->resolve($token);
        if ($card === null) {
            return response()->json(['valid' => false], 404);
        }

        $effective = $this->effectiveStatus($card, $employee);
        $valid = $effective === IdCard::STATUS_ACTIVE;

        return response()->json([
            'valid' => $valid,
            'effective_status' => $effective,
            'card_number' => $card->card_number,
            'full_name' => trim(
                $this->latin($card->snap_last_name_lat, $card->snap_last_name).' '
                .$this->latin($card->snap_first_name_lat, $card->snap_first_name).' '
                .$this->latin($card->snap_middle_name_lat, $card->snap_middle_name)
            ),
            'position' => $this->latin($card->snap_position_lat, $card->snap_position),
            'department' => $this->latin($card->snap_department_lat, $card->snap_department),
            'organization' => $this->latin($card->snap_organization_lat, $card->snap_organization),
            'issued_at' => $card->issued_at->format('Y-m-d'),
            'expires_at' => $card->expires_at->format('Y-m-d'),
            'photo_url' => $valid ? '/api/public/id-cards/verify/'.$token.'/photo' : null,
        ]);
    }

    public function photo(string $token): BinaryFileResponse|JsonResponse
    {
        [$card, $employee] = $this->resolve($token);
        if ($card === null || $employee === null
            || $this->effectiveStatus($card, $employee) !== IdCard::STATUS_ACTIVE) {
            return response()->json(['valid' => false], 404);
        }

        $path = $employee->photo_path;
        if ($path === null || $path === '' || ! Storage::disk('local')->exists($path)) {
            return response()->json(['valid' => false], 404);
        }

        return response()->file(Storage::disk('local')->path($path), [
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    /** @return array{0: ?IdCard, 1: ?Employee} */
    private function resolve(string $token): array
    {
        if (preg_match(self::TOKEN_PATTERN, $token) !== 1) {
            return [null, null];
        }

        // Tenant scope'ni aniq chetlab o'tish (public endpoint).
        $card = IdCard::withoutGlobalScopes()->where('verify_token', $token)->first();
        if ($card === null) {
            return [null, null];
        }

        // withoutGlobalScopes tenant + soft-delete scope'larini o'chiradi: arxivdagi xodim ham topiladi.
        $employee = Employee::withoutGlobalScopes()->whereKey($card->employee_id)->first();

        return [$card, $employee];
    }

    /** Lotin snapshot; yo'q bo'lsa kirilldan transliteratsiya (backfill'dan oldingi kartalar). */
    private function latin(?string $lat, ?string $cyr): ?string
    {
        return $lat !== null && $lat !== '' ? $lat : UzLatinTransliterator::transliterate($cyr);
    }

    /** Arxivdagi (yoki yo'q) xodim kartasi — revoked deb hisoblanadi. */
    private function effectiveStatus(IdCard $card, ?Employee $employee): string
    {
        if ($employee === null || $employee->trashed()) {
            return IdCard::STATUS_REVOKED;
        }

        return $card->effectiveStatus();
    }
}
