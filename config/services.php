<?php

return [
    'zibal' => ['base_url' => env('ZIBAL_BASE_URL', 'https://gateway.zibal.ir/v1'), 'merchant' => env('ZIBAL_MERCHANT')],
    'zarinpal' => ['base_url' => env('ZARINPAL_BASE_URL', 'https://payment.zarinpal.com/pg/v4'), 'merchant_id' => env('ZARINPAL_MERCHANT_ID'), 'currency' => env('PAYMENT_CURRENCY', 'IRR')],
    'kavenegar' => ['api_key' => env('KAVENEGAR_API_KEY'), 'sender' => env('KAVENEGAR_SENDER'), 'verify_template' => env('KAVENEGAR_VERIFY_TEMPLATE')],
    'melipayamak' => ['username' => env('MELIPAYAMAK_USERNAME'), 'password' => env('MELIPAYAMAK_PASSWORD'), 'sender' => env('MELIPAYAMAK_SENDER'), 'otp_body_id' => env('MELIPAYAMAK_OTP_BODY_ID'), 'base_url' => env('MELIPAYAMAK_BASE_URL', 'https://rest.payamak-panel.com/api/SendSMS')],
    'bots' => [
        'telegram' => ['base_url' => env('TELEGRAM_BOT_API', 'https://api.telegram.org')],
        'bale' => ['base_url' => env('BALE_BOT_API', 'https://tapi.bale.ai')],
        'eitaa' => ['base_url' => env('EITAA_BOT_API', 'https://eitaayar.ir/api')],
        'rubika' => ['base_url' => env('RUBIKA_BOT_API', 'https://botapi.rubika.ir/v3')],
    ],
];
