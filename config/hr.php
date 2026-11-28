<?php

declare(strict_types=1);

return [

    /*
    |--------------------------------------------------------------------------
    | Xizmat guvohnomasi (ID card)
    |--------------------------------------------------------------------------
    | verify_base_url — kartadagi QR kod ko'rsatadigan ochiq tekshirish sahifasi.
    | To'liq URL = verify_base_url + '/' + verify_token.
    */
    'id_card' => [
        'verify_base_url' => env('HR_ID_CARD_VERIFY_BASE', 'https://hr.digital-xorazm.uz/verify'),
        // v1.3: muddat tugashiga shuncha kun qolganda `expiring_soon`.
        'expiry_warning_days' => (int) env('HR_ID_CARD_EXPIRY_WARNING_DAYS', 30),
    ],

];
