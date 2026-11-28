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
    ],

];
