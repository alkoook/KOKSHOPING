<?php

return [
    'admin' => [
        'name' => env('KOKSHOPING_ADMIN_NAME', 'KOKSHOPING Admin'),
        'email' => env('KOKSHOPING_ADMIN_EMAIL', 'admin@admin.com'),
        'password' => env('KOKSHOPING_ADMIN_PASSWORD', 'ChangeMe123!'),
    ],

    'storefront' => [
        'sham_cash_destination' => env('KOKSHOPING_SHAM_CASH_DESTINATION', ''),
    ],
];
