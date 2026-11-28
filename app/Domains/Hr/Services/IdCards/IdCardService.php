<?php

declare(strict_types=1);

namespace App\Domains\Hr\Services\IdCards;

use App\Domains\Hr\Models\Department;
use App\Domains\Hr\Models\Employee;
use App\Domains\Hr\Models\HrProfile;
use App\Domains\Hr\Models\IdCard;
use App\Domains\Hr\Models\IdCardEvent;
use App\Domains\Hr\Models\IdCardSetting;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

/**
 * Xizmat guvohnomasi biznes mantiqi: berish / qayta berish / bekor qilish / chop.
 * Barcha yozuvlar `hr` ulanishidagi bitta tranzaksiyada.
 */
class IdCardService
{
    public const REISSUE_REASON = 'Қайта берилди';

    public const RENEW_REASON = 'Муддати тугади — янгиланди';

    public const ARCHIVE_REASON = 'Ходим архивланди';

    public function issue(Employee $employee, ?int $validityYears, HrProfile $actor, string $reissueReason = self::REISSUE_REASON): IdCard
    {
        return DB::connection('hr')->transaction(function () use ($employee, $validityYears, $actor, $reissueReason): IdCard {
            // Bir vaqtda ikki marta berishni ketma-ketlashtirish (partial unique index ham himoya qiladi).
            $locked = Employee::withTrashed()->whereKey($employee->getKey())->lockForUpdate()->firstOrFail();

            $this->assertIssuable($locked);

            $settings = IdCardSetting::forHokimlik((string) $locked->hokimlik_id);
            $years = $validityYears ?? $settings->validity_years;
            $today = today();

            $organization = $settings->resolvedOrganizationTitle();
            $department = $locked->department_id !== null
                ? Department::query()->whereKey($locked->department_id)->value('name_cyr')
                : null;

            $previous = IdCard::query()
                ->where('employee_id', $locked->id)
                ->where('status', IdCard::STATUS_ACTIVE)
                ->lockForUpdate()
                ->first();

            if ($previous !== null) {
                $previous->update([
                    'status' => IdCard::STATUS_REVOKED,
                    'revoked_at' => now(),
                    'revoke_reason' => $reissueReason,
                ]);
            }

            $card = IdCard::create([
                'hokimlik_id' => $locked->hokimlik_id,
                'employee_id' => $locked->id,
                'card_number' => $this->nextCardNumber($settings),
                'issued_at' => $today,
                'expires_at' => $today->copy()->addYears($years),
                'status' => IdCard::STATUS_ACTIVE,
                'verify_token' => $this->newVerifyToken(),
                'snap_last_name' => $locked->last_name_cyr,
                'snap_first_name' => $locked->first_name_cyr,
                'snap_middle_name' => $locked->middle_name_cyr,
                'snap_position' => $locked->current_position,
                'snap_department' => $department,
                'snap_organization' => $organization,
                'snap_last_name_lat' => $this->latin($locked->last_name_lat, $locked->last_name_cyr),
                'snap_first_name_lat' => $this->latin($locked->first_name_lat, $locked->first_name_cyr),
                'snap_middle_name_lat' => $this->latin($locked->middle_name_lat, $locked->middle_name_cyr),
                'snap_position_lat' => UzLatinTransliterator::transliterate($locked->current_position),
                'snap_department_lat' => UzLatinTransliterator::transliterate($department),
                'snap_organization_lat' => UzLatinTransliterator::transliterate($organization),
                'snap_signature_path' => $this->pathOrNull($settings->signature_path),
                'snap_seal_path' => $this->pathOrNull($settings->seal_path),
                'snap_signer_title' => $settings->signer_title,
                'snap_signer_name' => $settings->signer_name,
                'issued_by' => $actor->getKey(),
                'printed_count' => 0,
            ]);

            if ($previous !== null) {
                $this->record($previous, IdCardEvent::ACTION_REISSUED, $actor, 'Янги карта №'.$card->card_number.' билан алмаштирилди');
            }
            $this->record($card, IdCardEvent::ACTION_ISSUED, $actor, $previous !== null ? 'Қайта берилди (олдинги №'.$previous->card_number.')' : null);

            return $card;
        });
    }

    /**
     * Muddati tugagan / tugayotgan kartalarni yangilaydi (yangi karta + eskisi `revoked`).
     * Har karta ALOHIDA hr tranzaksiyasida — biri xato bo'lsa qolganlari to'xtamaydi.
     *
     * @param  array<int, string>  $cardIds
     * @return array{renewed: array<int, IdCard>, skipped: array<int, array{card_id: string, reason: string}>}
     */
    public function renewMany(array $cardIds, HrProfile $actor): array
    {
        $renewed = [];
        $skipped = [];

        foreach ($cardIds as $cardId) {
            try {
                $result = DB::connection('hr')->transaction(fn () => $this->renewOne($cardId, $actor));
            } catch (ValidationException $e) {
                $result = $this->firstMessage($e);
            } catch (\Throwable $e) {
                report($e);
                $result = 'Кутилмаган хато.';
            }

            if ($result instanceof IdCard) {
                $renewed[] = $result;
            } else {
                $skipped[] = ['card_id' => $cardId, 'reason' => $result];
            }
        }

        return ['renewed' => $renewed, 'skipped' => $skipped];
    }

    /**
     * Rasmi bor va faol kartasi yo'q xodimlarga karta beradi.
     *
     * @param  array<int, string>  $employeeIds
     * @return array{issued: array<int, IdCard>, skipped: array<int, array{employee_id: string, reason: string}>}
     */
    public function issueBatch(array $employeeIds, ?int $validityYears, HrProfile $actor): array
    {
        $issued = [];
        $skipped = [];

        foreach ($employeeIds as $employeeId) {
            try {
                $result = DB::connection('hr')->transaction(fn () => $this->issueOne($employeeId, $validityYears, $actor));
            } catch (ValidationException $e) {
                $result = $this->firstMessage($e);
            } catch (\Throwable $e) {
                report($e);
                $result = 'Кутилмаган хато.';
            }

            if ($result instanceof IdCard) {
                $issued[] = $result;
            } else {
                $skipped[] = ['employee_id' => $employeeId, 'reason' => $result];
            }
        }

        return ['issued' => $issued, 'skipped' => $skipped];
    }

    /** @return IdCard|string yangi karta yoki o'tkazib yuborish sababi */
    private function renewOne(string $cardId, HrProfile $actor): IdCard|string
    {
        // Qulf tartibi `issue` bilan bir xil: avval xodim, keyin karta (deadlock'ning oldini oladi).
        $employeeId = IdCard::query()->whereKey($cardId)->value('employee_id');
        if ($employeeId === null) {
            return 'Гувоҳнома топилмади.';
        }

        $employee = Employee::withTrashed()->whereKey($employeeId)->lockForUpdate()->first();
        if ($employee === null || $employee->trashed()) {
            return 'Ходим архивда.';
        }

        $card = IdCard::query()->whereKey($cardId)->where('employee_id', $employee->id)->lockForUpdate()->first();
        if ($card === null) {
            return 'Гувоҳнома топилмади.';
        }

        if ($card->status !== IdCard::STATUS_ACTIVE) {
            return 'Гувоҳнома бекор қилинган.';
        }

        if ($card->effectiveStatus() === IdCard::STATUS_ACTIVE && ! $card->isExpiringSoon()) {
            return 'Муддати тугашига ҳали кўп вақт бор.';
        }

        return $this->issue($employee, null, $actor, self::RENEW_REASON);
    }

    /** @return IdCard|string */
    private function issueOne(string $employeeId, ?int $validityYears, HrProfile $actor): IdCard|string
    {
        $employee = Employee::query()->whereKey($employeeId)->lockForUpdate()->first();
        if ($employee === null) {
            return 'Ходим топилмади ёки архивда.';
        }

        $hasActive = IdCard::query()
            ->where('employee_id', $employee->id)
            ->effectiveStatus(IdCard::STATUS_ACTIVE)
            ->exists();
        if ($hasActive) {
            return 'Ходимда амалдаги гувоҳнома бор.';
        }

        return $this->issue($employee, $validityYears, $actor);
    }

    private function firstMessage(ValidationException $e): string
    {
        foreach ($e->errors() as $messages) {
            if ($messages !== []) {
                return (string) $messages[0];
            }
        }

        return 'Текширув хатоси.';
    }

    public function revoke(IdCard $card, string $status, string $reason, HrProfile $actor): IdCard
    {
        return DB::connection('hr')->transaction(function () use ($card, $status, $reason, $actor): IdCard {
            $fresh = IdCard::query()->whereKey($card->getKey())->lockForUpdate()->firstOrFail();

            if ($fresh->status !== IdCard::STATUS_ACTIVE) {
                throw ValidationException::withMessages(['status' => ['Гувоҳнома аллақачон бекор қилинган.']]);
            }

            $fresh->update([
                'status' => $status,
                'revoked_at' => now(),
                'revoke_reason' => $reason,
            ]);
            $this->record($fresh, IdCardEvent::ACTION_REVOKED, $actor, ($status === IdCard::STATUS_LOST ? 'Йўқолган: ' : '').$reason);

            return $fresh;
        });
    }

    public function markPrinted(IdCard $card, HrProfile $actor): IdCard
    {
        return DB::connection('hr')->transaction(function () use ($card, $actor): IdCard {
            $fresh = IdCard::query()->whereKey($card->getKey())->lockForUpdate()->firstOrFail();

            $employee = Employee::withTrashed()->whereKey($fresh->employee_id)->first();
            if ($fresh->effectiveStatus() !== IdCard::STATUS_ACTIVE || $employee === null || $employee->trashed()) {
                throw ValidationException::withMessages(['status' => ['Бекор қилинган гувоҳномани чоп этиб бўлмайди.']]);
            }

            $fresh->update([
                'printed_count' => $fresh->printed_count + 1,
                'last_printed_at' => now(),
            ]);
            $this->record($fresh, IdCardEvent::ACTION_PRINTED, $actor, null);

            return $fresh;
        });
    }

    /**
     * Ходим архивланганда фаол картани бекор қилади. Чақирувчи `hr` транзакциясини
     * очган бўлиши керак. Тикланганда карта қайта фаоллашмайди.
     */
    public function revokeForArchivedEmployee(string $employeeId, HrProfile $actor): void
    {
        $card = IdCard::query()
            ->where('employee_id', $employeeId)
            ->where('status', IdCard::STATUS_ACTIVE)
            ->lockForUpdate()
            ->first();

        if ($card === null) {
            return;
        }

        $card->update([
            'status' => IdCard::STATUS_REVOKED,
            'revoked_at' => now(),
            'revoke_reason' => self::ARCHIVE_REASON,
        ]);
        $this->record($card, IdCardEvent::ACTION_REVOKED, $actor, self::ARCHIVE_REASON);
    }

    private function assertIssuable(Employee $employee): void
    {
        if ($employee->trashed()) {
            throw ValidationException::withMessages(['employee' => ['Архивдаги ходимга гувоҳнома берилмайди.']]);
        }

        $photo = $employee->photo_path;
        if ($photo === null || $photo === '' || ! Storage::disk('local')->exists($photo)) {
            throw ValidationException::withMessages(['photo' => ['Гувоҳнома учун ходим расми шарт']]);
        }

        if ($employee->hokimlik_id === null) {
            throw ValidationException::withMessages(['employee' => ['Ходимнинг ҳокимлиги аниқланмаган.']]);
        }
    }

    private function nextCardNumber(IdCardSetting $settings): string
    {
        $next = DB::connection('hr')->selectOne("SELECT nextval('employee_id_card_number_seq') AS n")->n;
        $prefix = $settings->card_number_prefix !== null && $settings->card_number_prefix !== ''
            ? $settings->card_number_prefix
            : IdCardSetting::DEFAULT_PREFIX;

        return sprintf('%s-%05d', $prefix, (int) $next);
    }

    /** Xodimning lotin maydoni bo'lsa o'sha, aks holda kirilldan transliteratsiya. */
    private function latin(?string $lat, ?string $cyr): ?string
    {
        return $lat !== null && trim($lat) !== '' ? $lat : UzLatinTransliterator::transliterate($cyr);
    }

    private function pathOrNull(?string $path): ?string
    {
        return $path !== null && $path !== '' ? $path : null;
    }

    /** random_bytes(32) -> base64url (43 belgi, 256 bit). */
    private function newVerifyToken(): string
    {
        return rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
    }

    private function record(IdCard $card, string $action, HrProfile $actor, ?string $note): void
    {
        IdCardEvent::create([
            'card_id' => $card->id,
            'action' => $action,
            'user_id' => $actor->getKey(),
            'note' => $note,
        ]);
    }
}
