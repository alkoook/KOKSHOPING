<?php

return [
    'admin' => [
        'name' => env('KOKSHOPING_ADMIN_NAME', 'KOKSHOPING Admin'),
        'email' => env('KOKSHOPING_ADMIN_EMAIL'),
        'password' => env('KOKSHOPING_ADMIN_PASSWORD'),
    ],

    'storefront' => [
        'sham_cash_destination' => env('KOKSHOPING_SHAM_CASH_DESTINATION', ''),
    ],
];
