<?php

return [
    'installation' => env('KOKILO_INSTALLATION', 'branch1'),

    'master' => [
        'database' => env('KOKILO_MASTER_DATABASE'),
        'database_user' => env('KOKILO_MASTER_DATABASE_USER'),
    ],

    'reporting' => [
        'inbound_token' => env('KOKILO_REPORTING_INBOUND_TOKEN'),
        'branches' => [
            'branch1' => [
                'url' => env('KOKILO_REPORTING_BRANCH1_URL', 'https://kokilo-sy.com'),
                'token' => env('KOKILO_REPORTING_BRANCH1_TOKEN'),
            ],
            'branch2' => [
                'url' => env('KOKILO_REPORTING_BRANCH2_URL', 'https://branch2.kokilo-sy.com'),
                'token' => env('KOKILO_REPORTING_BRANCH2_TOKEN'),
            ],
        ],
        'fresh_seconds' => 300,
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
