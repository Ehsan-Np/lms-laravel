<?php

namespace App\Services\Notifications\Sms;

interface SmsGateway
{
    public function send(string $to, string $message, array $credentials, array $options = []): array;

    public function sendOtp(string $to, string $code, array $credentials): array;
}
