<?php

namespace Tests\Unit;

use App\Models\Payment;
use App\Services\Billing\ZarinpalGateway;
use App\Services\Billing\ZibalGateway;
use RuntimeException;
use Tests\TestCase;

class PaymentGatewayVerificationTest extends TestCase
{
    public function test_zibal_rejects_callback_track_id_mismatch_before_provider_call(): void
    {
        $payment = new Payment;
        $payment->forceFill(['id' => '01JTESTPAYMENT00000000000000', 'gateway_track_id' => 'expected-track', 'amount_rial' => 1000]);
        $this->expectException(RuntimeException::class);
        app(ZibalGateway::class)->verify($payment, ['trackId' => 'forged-track'], ['merchant' => 'test']);
    }

    public function test_zarinpal_rejects_authority_mismatch_before_provider_call(): void
    {
        $payment = new Payment;
        $payment->forceFill(['id' => '01JTESTPAYMENT00000000000000', 'gateway_track_id' => 'expected-authority', 'amount_rial' => 1000]);
        $this->expectException(RuntimeException::class);
        app(ZarinpalGateway::class)->verify($payment, ['Authority' => 'forged-authority', 'Status' => 'OK'], ['merchant_id' => 'test']);
    }
}
