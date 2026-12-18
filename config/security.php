<?php

return [
    // See App\Modulos\Autenticacion\LimiteIntentosLogin. Every request reaches the API as 127.0.0.1, so there is no
    // per-IP limit: attempts count per uid+device (device cookie) or, without it, per uid and in one global bucket.
    'login' => [
        'throttle_enabled' => env('LOGIN_THROTTLE_ENABLED', true),
        'max_attempts' => (int) env('LOGIN_MAX_ATTEMPTS', 5),
        'max_attempts_per_device' => (int) env('LOGIN_MAX_ATTEMPTS_PER_DEVICE', 5),
        'max_attempts_unknown_device' => (int) env('LOGIN_MAX_ATTEMPTS_UNKNOWN_DEVICE', 30),
        'decay_seconds' => (int) env('LOGIN_DECAY_SECONDS', 300),
        'device_cookie_days' => (int) env('LOGIN_DEVICE_COOKIE_DAYS', 180),
    ],
    // Per-user limit of the expensive read queries (throttle:sialu-consultas in routes/api.php).
    'consultas' => [
        'per_minute' => (int) env('CONSULTAS_MAX_PER_MINUTE', 30),
    ],
    'monthly_pdf' => [
        'max_downloads' => (int) env('MONTHLY_PDF_MAX_DOWNLOADS', 6),
        'window_seconds' => (int) env('MONTHLY_PDF_WINDOW_SECONDS', 300),
    ],
];
