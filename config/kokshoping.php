<?php

return [
    'installation' => env('KOKILO_INSTALLATION', 'branch1'),

    'master' => [
        'database' => env('KOKILO_MASTER_DATABASE'),
        'database_user' => env('KOKILO_MASTER_DATABASE_USER'),
    ],

    'admin' => [
        'name' => env('KOKSHOPING_ADMIN_NAME', 'KOKILO Admin'),
        'email' => env('KOKSHOPING_ADMIN_EMAIL'),
        'password' => env('KOKSHOPING_ADMIN_PASSWORD'),
    ],

    'storefront' => [
        'sham_cash_destination' => env('KOKSHOPING_SHAM_CASH_DESTINATION', ''),
    ],
];
