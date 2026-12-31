<?php

namespace Tests\Unit;

use App\Models\Payment;
use App\Services\Billing\ZibalGateway;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use Tests\TestCase;

class ZibalGatewayVerificationTest extends TestCase
{
    public function test_successful_verification_requires_exact_server_side_amount_match(): void
    {
        Http::fake(['*' => Http::response(['result' => 100, 'amount' => 125000, 'refNumber' => 'ref-1', 'cardNumber' => '****1234'], 200)]);
        $payment = new Payment(['amount_rial' => 125000, 'gateway_track_id' => 'track-1']);
        $result = (new ZibalGateway)->verify($payment, ['trackId' => 'track-1'], ['merchant' => 'test']);
        $this->assertSame('ref-1', $result['reference']);
        $this->assertSame('****1234', $result['card_masked']);
    }

    public function test_missing_or_mismatched_verified_amount_is_rejected(): void
    {
        $payment = new Payment(['amount_rial' => 125000, 'gateway_track_id' => 'track-1']);
        Http::fake(['*' => Http::response(['result' => 100, 'refNumber' => 'ref-1'], 200)]);
        try {
            (new ZibalGateway)->verify($payment, ['trackId' => 'track-1'], ['merchant' => 'test']);
            $this->fail('A missing provider amount must never settle an invoice.');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('amount', $e->getMessage());
        }
        Http::fake(['*' => Http::response(['result' => 100, 'amount' => 125001, 'refNumber' => 'ref-2'], 200)]);
        try {
            (new ZibalGateway)->verify($payment, ['trackId' => 'track-1'], ['merchant' => 'test']);
            $this->fail('A mismatched provider amount must never settle an invoice.');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('amount', $e->getMessage());
        }
    }
}
