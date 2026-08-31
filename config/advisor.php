<?php

return [
    'datasets_dir' => base_path('data/processed'),
    'uploads_dir' => base_path('data/uploads'),
    'updates_dir' => base_path('data/updates'),
    'raw_dir' => base_path('data/raw'),
    'default_profile' => resource_path('league/default_profile.json'),
    'identity_overrides' => resource_path('league/identity_overrides.json'),
    'seed_dataset' => filter_var(env('ADVISOR_SEED_DATASET', true), FILTER_VALIDATE_BOOLEAN),
    'users' => [
        [
            'name' => env('APP_OWNER_NAME', 'Vincenzo'),
            'email' => env('APP_OWNER_EMAIL', 'vincenzo@astario.local'),
            'password' => env('APP_OWNER_PASSWORD'),
        ],
        [
            'name' => env('APP_PARTNER_NAME', 'Socio'),
            'email' => env('APP_PARTNER_EMAIL', 'socio@astario.local'),
            'password' => env('APP_PARTNER_PASSWORD'),
        ],
    ],
];
