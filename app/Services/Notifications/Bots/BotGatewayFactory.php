<?php

namespace App\Services\Notifications\Bots;

use InvalidArgumentException;

class BotGatewayFactory
{
    public function make(string $platform): BotGateway
    {
        return match ($platform) {
            'telegram' => app(TelegramBotGateway::class), 'bale' => app(BaleBotGateway::class),
            'eitaa' => app(EitaaBotGateway::class), 'rubika' => app(RubikaBotGateway::class),
            default => throw new InvalidArgumentException('پلتفرم ربات پشتیبانی نمی‌شود.'),
        };
    }
}
