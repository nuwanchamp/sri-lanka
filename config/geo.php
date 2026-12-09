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
        'api_key_per_minute' => 60,
        'public_per_minute' => 30,
    ],
];
