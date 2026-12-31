<?php

namespace App\Services\Billing;

use App\Models\Payment;

interface PaymentGateway
{
    /** Return ['track_id' => string, 'redirect_url' => string]. */
    public function create(Payment $payment, array $credentials, string $callbackUrl): array;

    /** Return normalized verified payment data; never trust browser callback as proof. */
    public function verify(Payment $payment, array $callback, array $credentials): array;
}
