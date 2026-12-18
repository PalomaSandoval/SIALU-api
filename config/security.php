<?php

return [
    'login' => [
        'throttle_enabled' => env('LOGIN_THROTTLE_ENABLED', true),
        'max_attempts' => (int) env('LOGIN_MAX_ATTEMPTS', 5),
        'max_attempts_per_ip' => (int) env('LOGIN_MAX_ATTEMPTS_PER_IP', 30),
        'decay_seconds' => (int) env('LOGIN_DECAY_SECONDS', 300),
    ],
    'monthly_pdf' => [
        'max_downloads' => (int) env('MONTHLY_PDF_MAX_DOWNLOADS', 6),
        'window_seconds' => (int) env('MONTHLY_PDF_WINDOW_SECONDS', 300),
    ],
];
