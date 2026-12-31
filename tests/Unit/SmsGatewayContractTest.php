<?php

namespace Tests\Unit;

use App\Services\Notifications\Sms\KavenegarGateway;
use App\Services\Notifications\Sms\MeliPayamakGateway;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use Tests\TestCase;

class SmsGatewayContractTest extends TestCase
{
    public function test_melipayamak_otp_refuses_to_send_when_account_credentials_are_missing(): void
    {
        config(['services.melipayamak.username' => null, 'services.melipayamak.password' => null]);
        Http::fake();
        try {
            $this->expectException(RuntimeException::class);
            $this->expectExceptionMessage('MeliPayamak credentials are incomplete.');
            (new MeliPayamakGateway)->sendOtp('09120000000', '123456', ['otp_body_id' => '1234']);
        } finally {
            Http::assertNothingSent();
        }
    }

    public function test_melipayamak_otp_uses_the_approved_pattern_endpoint_and_returns_provider_reference(): void
    {
        Http::fake(['https://rest.payamak-panel.com/api/SendSMS/BaseServiceNumber' => Http::response('456789', 200)]);
        $result = (new MeliPayamakGateway)->sendOtp('09120000000', '123456', ['username' => 'account-user', 'password' => 'account-password', 'otp_body_id' => '1234']);
        $this->assertSame(['provider_message_id' => '456789'], $result);
        Http::assertSent(fn (Request $request) => $request->url() === 'https://rest.payamak-panel.com/api/SendSMS/BaseServiceNumber' && $request['username'] === 'account-user' && $request['password'] === 'account-password' && $request['to'] === '09120000000' && $request['text'] === '123456' && $request['bodyId'] === '1234');
    }

    public function test_kavenegar_rejects_provider_level_failure_even_when_http_succeeds(): void
    {
        Http::fake(['https://api.kavenegar.com/*' => Http::response(['return' => ['status' => 403], 'entries' => []], 200)]);
        try {
            $this->expectException(RuntimeException::class);
            $this->expectExceptionMessage('Kavenegar rejected SMS request.');
            (new KavenegarGateway)->send('09120000000', 'Message', ['api_key' => 'test-key', 'sender' => '1000']);
        } finally {
            Http::assertSent(fn (Request $request) => str_contains($request->url(), '/v1/test-key/sms/send.json') && $request['receptor'] === '09120000000' && $request['message'] === 'Message');
        }
    }
}
