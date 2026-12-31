<?php

namespace App\Services\Notifications\Sms;

use Illuminate\Support\Facades\Http;
use RuntimeException;

class KavenegarGateway implements SmsGateway
{
    public function send(string $to, string $message, array $credentials, array $options = []): array
    {
        $key = $credentials['api_key'] ?? config('services.kavenegar.api_key');
        if (! $key) {
            throw new RuntimeException('Kavenegar API key is not configured.');
        }
        $data = Http::asForm()->timeout(15)->post("https://api.kavenegar.com/v1/{$key}/sms/send.json", [
            'receptor' => $to, 'message' => $message, 'sender' => $credentials['sender'] ?? config('services.kavenegar.sender'),
        ])->throw()->json();
        $return = $data['return'] ?? [];
        if ((int) ($return['status'] ?? 0) !== 200) {
            throw new RuntimeException('Kavenegar rejected SMS request.');
        }

        return ['provider_message_id' => (string) (($data['entries'][0]['messageid'] ?? ''))];
    }

    public function sendOtp(string $to, string $code, array $credentials): array
    {
        $key = $credentials['api_key'] ?? config('services.kavenegar.api_key');
        $template = $credentials['verify_template'] ?? config('services.kavenegar.verify_template');
        if (! $key || ! $template) {
            throw new RuntimeException('Kavenegar OTP template is not configured.');
        }
        $data = Http::asForm()->timeout(15)->post("https://api.kavenegar.com/v1/{$key}/verify/lookup.json", ['receptor' => $to, 'token' => $code, 'template' => $template])->throw()->json();
        if ((int) (($data['return']['status'] ?? 0)) !== 200) {
            throw new RuntimeException('Kavenegar OTP request failed.');
        }

        return ['provider_message_id' => (string) (($data['entries'][0]['messageid'] ?? ''))];
    }
}
