<?php

namespace App\Services\Notifications\Bots;

interface BotGateway
{
    public function sendText(string $chatId, string $text, array $credentials): array;
}
