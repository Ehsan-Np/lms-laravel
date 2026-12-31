<?php

namespace App\Services\Notifications\Sms;

use Illuminate\Support\Facades\Http;
use RuntimeException;

class MeliPayamakGateway implements SmsGateway
{
    public function send(string $to, string $message, array $credentials, array $options = []): array
    {
        $username = $credentials['username'] ?? config('services.melipayamak.username');
        $password = $credentials['password'] ?? config('services.melipayamak.password');
        $sender = $credentials['sender'] ?? config('services.melipayamak.sender');
        if (! $username || ! $password || ! $sender) {
            throw new RuntimeException('MeliPayamak credentials are incomplete.');
        }
        $data = Http::asJson()->timeout(15)->post(rtrim(config('services.melipayamak.base_url'), '/'), [
            'username' => $username, 'password' => $password, 'to' => $to, 'from' => $sender, 'text' => $message, 'isFlash' => false,
        ])->throw()->json();
        $value = $data['Value'] ?? $data['value'] ?? null;
        if (! is_numeric($value) || (int) $value <= 0) {
            throw new RuntimeException('MeliPayamak rejected SMS request.');
        }

        return ['provider_message_id' => (string) $value];
    }

    public function sendOtp(string $to, string $code, array $credentials): array
    {
        $bodyId = $credentials['otp_body_id'] ?? config('services.melipayamak.otp_body_id');
        if (! $bodyId) {
            throw new RuntimeException('MeliPayamak approved OTP pattern/body id is required.');
        }
        // Use the provider's approved service pattern endpoint. Never send OTP through an advertising sender.
        $username = $credentials['username'] ?? config('services.melipayamak.username');
        $password = $credentials['password'] ?? config('services.melipayamak.password');
        if (! is_string($username) || trim($username) === '' || ! is_string($password) || trim($password) === '') {
            throw new RuntimeException('MeliPayamak credentials are incomplete.');
        }
        $response = Http::asForm()->timeout(15)->post('https://rest.payamak-panel.com/api/SendSMS/BaseServiceNumber', [
            'username' => $username, 'password' => $password, 'to' => $to, 'text' => $code, 'bodyId' => $bodyId,
        ])->throw()->body();
        if (! is_numeric(trim($response)) || (int) trim($response) <= 0) {
            throw new RuntimeException('MeliPayamak OTP request failed.');
        }

        return ['provider_message_id' => trim($response)];
    }
}
