<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\BotConnection;
use App\Models\BotLinkToken;
use App\Models\Organization;
use App\Models\OrganizationIntegration;
use App\Models\OrganizationMembership;
use App\Models\User;
use App\Services\AuditLogger;
use App\Services\Notifications\Bots\BotGatewayFactory;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;

class BotWebhookController extends Controller
{
    public function receive(Request $request, string $organizationId, string $platform, AuditLogger $audit, BotGatewayFactory $gateways)
    {
        abort_unless(in_array($platform, ['telegram', 'bale', 'eitaa', 'rubika'], true), 404);
        abort_unless(Organization::whereKey($organizationId)->where('status', 'active')->exists(), 404);
        $integration = OrganizationIntegration::where('organization_id', $organizationId)->where('provider', 'bot_'.$platform)->where('enabled', true)->firstOrFail();
        $expected = (string) data_get($integration->credentials ?? [], 'webhook_secret', '');
        $provided = (string) ($request->header('X-Bot-Webhook-Secret') ?? $request->header('X-Telegram-Bot-Api-Secret-Token') ?? $request->header('X-Bale-Webhook-Secret') ?? '');
        abort_unless($expected !== '' && hash_equals($expected, $provided), 403);

        [$chatId,$text] = $this->parseIncoming($platform, $request->all());
        if (! $chatId || ! $text) {
            return response()->json(['ok' => true]);
        }
        if (preg_match('/^(?:\/start\s+|start\s+)([A-Za-z0-9_-]{24,80})$/u', trim($text), $m)) {
            $hash = hash_hmac('sha256', $m[1], (string) config('app.key'));
            $connection = DB::transaction(function () use ($hash, $organizationId, $platform, $chatId) {
                $activeOrganization = Organization::whereKey($organizationId)->where('status', 'active')->lockForUpdate()->first();
                if (! $activeOrganization) {
                    return null;
                }
                $link = BotLinkToken::where('token_hash', $hash)->where('organization_id', $organizationId)->where('platform', $platform)->whereNull('used_at')->where('expires_at', '>', now())->lockForUpdate()->first();
                if (! $link) {
                    return null;
                }
                $user = User::whereKey($link->user_id)->where('status', 'active')->lockForUpdate()->first();
                if (! $user) {
                    return null;
                }
                if (! $user->is_platform_admin) {
                    $membership = OrganizationMembership::where('organization_id', $organizationId)->where('user_id', $user->id)->where('role_key', '!=', 'platform_admin')->activeAt()->lockForUpdate()->first();
                    if (! $membership) {
                        return null;
                    }
                }
                $link->update(['used_at' => now()]);

                return BotConnection::updateOrCreate(['organization_id' => $organizationId, 'user_id' => $user->id, 'platform' => $platform], ['id' => (string) Str::ulid(), 'external_chat_id' => $chatId, 'status' => 'active', 'connected_at' => now(), 'last_seen_at' => now()]);
            }, 3);
            if ($connection) {
                $audit->record('bot.link_completed', $organizationId, $connection, ['platform' => $platform]);
                // Send confirmation through the same configured bot; credentials never leave the server.
                try {
                    $gateways->make($platform)->sendText($chatId, 'اتصال ربات مدرسه‌یار با موفقیت انجام شد.', $integration->credentials ?? []);
                } catch (Throwable $e) {
                    logger()->warning('Bot link confirmation failed', ['platform' => $platform, 'exception' => get_class($e)]);
                }
            }
        }

        return response()->json(['ok' => true]);
    }

    private function parseIncoming(string $platform, array $payload): array
    {
        $message = match ($platform) {
            'telegram','bale' => data_get($payload, 'message'),
            'eitaa' => data_get($payload, 'message') ?? data_get($payload, 'result.message'),
            'rubika' => data_get($payload, 'update.new_message') ?? data_get($payload, 'new_message'),
        };
        $chat = data_get($message, 'chat.id') ?? data_get($message, 'chat_id') ?? data_get($payload, 'update.chat_id');
        $from = data_get($message, 'from.id') ?? data_get($message, 'sender_id');
        $chatId = $chat ?? $from;
        $text = data_get($message, 'text') ?? data_get($payload, 'update.new_message.text');

        return [$chatId ? (string) $chatId : null, is_string($text) ? $text : null];
    }
}
