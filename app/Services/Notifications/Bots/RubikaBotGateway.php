<?php

namespace App\Services\Notifications\Bots;

use Illuminate\Support\Facades\Http;
use RuntimeException;

class RubikaBotGateway implements BotGateway
{
    public function sendText(string $chatId, string $text, array $credentials): array
    {
        $token = $credentials['bot_token'] ?? null;
        if (! $token) {
            throw new RuntimeException('Rubika bot token is missing.');
        }
        $body = Http::asJson()->timeout(15)->post(rtrim(config('services.bots.rubika.base_url'), '/')."/{$token}/sendMessage", ['chat_id' => $chatId, 'text' => $text])->throw()->json();
        if (($body['status'] ?? null) !== 'OK') {
            throw new RuntimeException('Rubika API rejected the message.');
        }

        return ['provider_message_id' => (string) ($body['data']['message_id'] ?? '')];
    }
}
