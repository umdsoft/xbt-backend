<?php

declare(strict_types=1);

namespace App\Domains\Hr\Http\Controllers\Api\IdCards;

use App\Domains\Hr\Http\Controllers\Api\HrController;
use App\Domains\Hr\Http\Requests\IdCards\UpdateIdCardSettingsRequest;
use App\Domains\Hr\Models\IdCardSetting;
use App\Domains\Hr\Services\IdCards\IdCardPresenter;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

class IdCardSettingsController extends HrController
{
    private const LOGO_DIR = 'id-card-logos';

    /** Yuklanadigan imzo/muhr: maydon => papka (private `local` disk). */
    private const IMAGES = ['signature' => 'id-card-signatures', 'seal' => 'id-card-seals'];

    public function show(): JsonResponse
    {
        return response()->json(['settings' => IdCardPresenter::settings($this->current())]);
    }

    public function update(UpdateIdCardSettingsRequest $request): JsonResponse
    {
        $hokimlikId = $this->hokimlikId();
        $data = $request->safe()->only([
            'organization_title', 'signer_title', 'signer_name', 'validity_years',
            'card_number_prefix', 'address', 'phone', 'website',
        ]);
        if (array_key_exists('signer_name', $data)) {
            $data['signer_name'] = (string) $data['signer_name'];
        }

        $oldLogo = null;
        $newLogo = null;

        try {
            $settings = DB::connection('hr')->transaction(function () use ($request, $hokimlikId, $data, &$oldLogo, &$newLogo) {
                // Биринчи сақлашдаги poyga: қатор бор бўлишини таъминлаб, кейин қулфлаймиз.
                $now = now();
                DB::connection('hr')->table('id_card_settings')->insertOrIgnore([
                    'id' => (string) \Illuminate\Support\Str::uuid(),
                    'hokimlik_id' => $hokimlikId,
                    'signer_title' => IdCardSetting::DEFAULT_SIGNER_TITLE,
                    'signer_name' => '',
                    'validity_years' => IdCardSetting::DEFAULT_VALIDITY_YEARS,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
                $settings = IdCardSetting::query()->where('hokimlik_id', $hokimlikId)->lockForUpdate()->firstOrFail();

                if ($request->hasFile('logo')) {
                    $newLogo = $request->file('logo')->store(self::LOGO_DIR, 'local');
                    $oldLogo = $settings->logo_path;
                    $data['logo_path'] = $newLogo;
                } elseif ($request->boolean('remove_logo')) {
                    $oldLogo = $settings->logo_path;
                    $data['logo_path'] = null;
                }

                // Imzo/muhr fayllari kartalar snapshot'i orqali ishora qilinadi: HECH QACHON o'chirilmaydi.
                foreach (self::IMAGES as $field => $dir) {
                    if ($request->hasFile($field)) {
                        $data[$field.'_path'] = $request->file($field)->store($dir, 'local');
                    } elseif ($request->boolean('remove_'.$field)) {
                        $data[$field.'_path'] = null;
                    }
                }

                $settings->fill($data)->save();

                return $settings;
            });
        } catch (\Throwable $e) {
            if ($newLogo !== null) {
                Storage::disk('local')->delete($newLogo);
            }
            throw $e;
        }

        if ($oldLogo !== null && $oldLogo !== '' && $oldLogo !== $settings->logo_path) {
            Storage::disk('local')->delete($oldLogo);
        }

        return response()->json(['settings' => IdCardPresenter::settings($settings->fresh() ?? $settings)]);
    }

    public function logo(): BinaryFileResponse
    {
        $path = $this->current()->logo_path;
        abort_if($path === null || $path === '', 404);
        abort_unless(Storage::disk('local')->exists($path), 404);

        // SVG ichidagi skriptni bloklash (auth route orqali beriladi, lekin baribir).
        return response()->file(Storage::disk('local')->path($path), [
            'Content-Security-Policy' => "default-src 'none'; style-src 'unsafe-inline'; sandbox",
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'private, max-age=300',
        ]);
    }

    public function signature(): BinaryFileResponse
    {
        return IdCardController::serveImage($this->current()->signature_path);
    }

    public function seal(): BinaryFileResponse
    {
        return IdCardController::serveImage($this->current()->seal_path);
    }

    private function current(): IdCardSetting
    {
        return IdCardSetting::forHokimlik($this->hokimlikId());
    }

    /** Sozlamalar tenant'ga bog'liq: global rejimda `?tenant=` majburiy. */
    private function hokimlikId(): string
    {
        $id = $this->tenant()->id();
        if ($id === null || $id === '') {
            throw ValidationException::withMessages(['tenant' => ['Ҳокимликни танланг.']]);
        }

        return $id;
    }
}
