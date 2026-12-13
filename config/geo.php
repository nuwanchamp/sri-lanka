<?php

return [
    'sri_lanka_bounds' => [
        'latitude' => [
            'min' => 5.9,
            'max' => 9.9,
        ],
        'longitude' => [
            'min' => 79.5,
            'max' => 81.9,
        ],
    ],
    'api_key_abilities' => [
        'allowed' => [
            'cities:nearest',
            'suggestions:write',
        ],
        'default' => [
            'cities:nearest',
        ],
    ],
    'rate_limits' => [
        'public_per_minute' => 30,
        'failed_keys_per_minute' => 10,
        'search_per_minute' => 10,
        'cursor_pages_per_day' => 50,
        'login_failures_per_email_per_hour' => 10,
        'login_trusted_source_days' => 30,
    ],
    'plans' => [
        'free' => [
            'per_minute' => 60,
            'per_day' => 1000,
        ],
        'pro' => [
            'per_minute' => 600,
            'per_day' => 50000,
        ],
    ],
];
