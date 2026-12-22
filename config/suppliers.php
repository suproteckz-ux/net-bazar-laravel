<?php

return [
    'chairs' => [
        'mode' => env('CHAIRS_SYNC_MODE', 'off'),
        'hash' => env('CHAIRS_SHA256', ''),
    ],
    'vivid' => [
        'mode' => env('VIVID_SYNC_MODE', 'off'),
        'hash' => env('VIVID_SHA256', ''),
        'images' => env('VIVID_IMAGES', false),
    ],
    'io' => [
        'offers_hash' => env('IO_OFFERS_SHA256', ''),
        'mode' => env('IO_SYNC_MODE', 'off'),
        'token' => env('IO_SYNC_TOKEN', ''),
        'pilot_products' => ['4607038892377', '4607030111902', '4607038893923', '4607038893763', '8716022682354'],
        'pilot_categories' => ['1697', '77472'],
    ],
];
