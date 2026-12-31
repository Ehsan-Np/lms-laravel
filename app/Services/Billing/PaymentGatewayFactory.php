<?php

namespace App\Services\Billing;

use InvalidArgumentException;

class PaymentGatewayFactory
{
    public function make(string $provider): PaymentGateway
    {
        return match ($provider) {
            'zibal' => app(ZibalGateway::class),
            'zarinpal' => app(ZarinpalGateway::class),
            default => throw new InvalidArgumentException('درگاه پرداخت پشتیبانی نمی‌شود.'),
        };
    }
}
