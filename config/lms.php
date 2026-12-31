<?php

return [
    'default_sms' => env('SMS_DEFAULT', 'kavenegar'),
    'default_payment' => env('PAYMENT_DEFAULT', 'zibal'),
    'payment_callback_url' => env('PAYMENT_CALLBACK_URL', env('APP_URL').'/api/v1/payments/callback'),
    'amount_currency' => 'IRR', // all payment amounts are stored as integer Rials; UI may display Toman.
    'bot_platforms' => ['telegram', 'bale', 'eitaa', 'rubika'],
    'otp' => ['ttl_seconds' => 300, 'max_attempts' => 5, 'resend_cooldown_seconds' => 60],
];
