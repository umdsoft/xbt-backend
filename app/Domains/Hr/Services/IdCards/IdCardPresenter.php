<?php

declare(strict_types=1);

namespace App\Domains\Hr\Services\IdCards;

use App\Domains\Hr\Models\IdCard;
use App\Domains\Hr\Models\IdCardSetting;

/**
 * Kontrakt bo'yicha JSON shakllari (snake_case). Frontend URL yasamaydi —
 * verify_url va photo_url shu yerda tayyorlanadi.
 */
class IdCardPresenter
{
    /** @return array<string, mixed> */
    public static function card(IdCard $card): array
    {
        return [
            'id' => $card->id,
            'employee_id' => $card->employee_id,
            'card_number' => $card->card_number,
            'issued_at' => $card->issued_at->format('Y-m-d'),
            'expires_at' => $card->expires_at->format('Y-m-d'),
            'status' => $card->status,
            'effective_status' => $card->effectiveStatus(),
            'revoked_at' => $card->revoked_at?->toIso8601String(),
            'revoke_reason' => $card->revoke_reason,
            'snap_last_name' => $card->snap_last_name,
            'snap_first_name' => $card->snap_first_name,
            'snap_middle_name' => $card->snap_middle_name,
            'snap_position' => $card->snap_position,
            'snap_department' => $card->snap_department,
            'snap_organization' => $card->snap_organization,
            'snap_signer_title' => $card->snap_signer_title,
            'snap_signer_name' => $card->snap_signer_name,
            'verify_url' => self::verifyUrl($card->verify_token),
            'photo_url' => '/api/hr/employees/'.$card->employee_id.'/photo',
            'logo_url' => self::hasLogo($card->setting)
                ? '/api/hr/id-cards/'.$card->id.'/logo'
                : null,
            'printed_count' => $card->printed_count,
            'last_printed_at' => $card->last_printed_at?->toIso8601String(),
            'created_at' => $card->created_at?->toIso8601String(),
        ];
    }

    /** @return array<string, mixed> */
    public static function listItem(IdCard $card): array
    {
        $employee = $card->employee;

        return self::card($card) + [
            'employee' => $employee === null ? null : [
                'id' => $employee->id,
                'last_name_cyr' => $employee->last_name_cyr,
                'first_name_cyr' => $employee->first_name_cyr,
                'middle_name_cyr' => $employee->middle_name_cyr,
            ],
        ];
    }

    /** @return array<string, mixed> */
    public static function settings(IdCardSetting $settings): array
    {
        return [
            'organization_title' => $settings->resolvedOrganizationTitle(),
            'signer_title' => $settings->signer_title,
            'signer_name' => $settings->signer_name,
            'validity_years' => $settings->validity_years,
            'logo_url' => self::hasLogo($settings)
                ? '/api/hr/id-card-settings/logo'
                : null,
        ];
    }

    private static function hasLogo(?IdCardSetting $settings): bool
    {
        return $settings !== null && $settings->logo_path !== null && $settings->logo_path !== '';
    }

    public static function verifyUrl(string $token): string
    {
        return rtrim((string) config('hr.id_card.verify_base_url'), '/').'/'.$token;
    }
}
