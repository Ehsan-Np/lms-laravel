<?php

namespace App\Services\Notifications\Sms;

use InvalidArgumentException;

class SmsGatewayFactory
{
    public function make(string $provider): SmsGateway
    {
        return match ($provider) {
            'kavenegar' => app(KavenegarGateway::class), 'melipayamak' => app(MeliPayamakGateway::class), default => throw new InvalidArgumentException('درگاه پیامک ناشناخته است.')
        };
    }
}
