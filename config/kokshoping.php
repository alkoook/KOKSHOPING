<?php

return [
    'installation' => env('KOKILO_INSTALLATION', 'branch1'),

    'admin' => [
        'name' => env('KOKSHOPING_ADMIN_NAME', 'KOKILO Admin'),
        'email' => env('KOKSHOPING_ADMIN_EMAIL'),
        'password' => env('KOKSHOPING_ADMIN_PASSWORD'),
    ],

    'storefront' => [
        'sham_cash_destination' => env('KOKSHOPING_SHAM_CASH_DESTINATION', ''),
    ],
];
