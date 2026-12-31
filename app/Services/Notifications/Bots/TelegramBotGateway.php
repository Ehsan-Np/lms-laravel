<?php

namespace App\Services\Notifications\Bots;

use Illuminate\Support\Facades\Http;
use RuntimeException;

class TelegramBotGateway implements BotGateway
{
    public function sendText(string $chatId, string $text, array $credentials): array
    {
        $token = $credentials['bot_token'] ?? null;
        if (! $token) {
            throw new RuntimeException('Telegram bot token is missing.');
        }
        $body = Http::asJson()->timeout(15)->post(rtrim(config('services.bots.telegram.base_url'), '/')."/bot{$token}/sendMessage", ['chat_id' => $chatId, 'text' => $text])->throw()->json();
        if (! ($body['ok'] ?? false)) {
            throw new RuntimeException('Telegram API rejected the message.');
        }

        return ['provider_message_id' => (string) ($body['result']['message_id'] ?? '')];
    }
}
