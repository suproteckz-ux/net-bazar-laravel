<?php

return [
    /*
    |--------------------------------------------------------------------------
    | Google Analytics 4 Measurement ID
    |--------------------------------------------------------------------------
    | Set GA4_MEASUREMENT_ID=G-XXXXXXXXXX in .env to enable analytics.
    | If empty, all GA4 scripts and events are suppressed — no errors.
    */
    'ga4_measurement_id' => env('GA4_MEASUREMENT_ID', ''),

    /*
    |--------------------------------------------------------------------------
    | Yandex Metrika Counter ID
    |--------------------------------------------------------------------------
    | Set YM_COUNTER_ID=91165048 in .env (or leave to use the default below).
    | Set to 0 or empty to suppress all Metrika scripts.
    */
    'ym_counter_id' => (int) env('YM_COUNTER_ID', 91165048),
];
