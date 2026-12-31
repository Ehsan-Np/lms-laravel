<?php

return [
    'name' => env('APP_NAME', 'Schoolyar LMS'), 'env' => env('APP_ENV', 'production'), 'debug' => (bool) env('APP_DEBUG', false),
    'installed' => (bool) env('APP_INSTALLED', false), 'version' => env('APP_VERSION', 'madreseyar-v1.0.0'),
    'url' => env('APP_URL', 'http://localhost'), 'timezone' => env('APP_TIMEZONE', 'Asia/Tehran'), 'locale' => env('APP_LOCALE', 'fa'),
    'fallback_locale' => env('APP_FALLBACK_LOCALE', 'en'), 'faker_locale' => env('APP_FAKER_LOCALE', 'fa_IR'),
    'cipher' => 'AES-256-CBC', 'key' => env('APP_KEY'), 'previous_keys' => array_filter(explode(',', (string) env('APP_PREVIOUS_KEYS', ''))),
    'maintenance' => ['driver' => env('APP_MAINTENANCE_DRIVER', 'file'), 'store' => env('APP_MAINTENANCE_STORE', 'file')],
];
