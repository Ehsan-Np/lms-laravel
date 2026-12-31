<?php

namespace App\Jobs;

use App\Models\NotificationDelivery;
use App\Models\OrganizationIntegration;
use App\Services\Notifications\Bots\BotGatewayFactory;
use App\Services\Notifications\Sms\SmsGatewayFactory;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\DB;
use Throwable;

class DeliverNotification implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 5;

    public array $backoff = [10, 30, 120, 300, 900];

    private const STALE_AFTER_MINUTES = 15;

    public function __construct(public string $deliveryId) {}

    public function handle(BotGatewayFactory $bots, SmsGatewayFactory $sms): void
    {
        $claimed = DB::transaction(function () {
            $delivery = NotificationDelivery::whereKey($this->deliveryId)->lockForUpdate()->firstOrFail();
            if (in_array($delivery->status, ['sent', 'delivered', 'failed'], true)) {
                return false;
            }
            if ($delivery->status === 'sending' && $delivery->updated_at && $delivery->updated_at->gt(now()->subMinutes(self::STALE_AFTER_MINUTES))) {
                return false;
            }
            $delivery->forceFill(['status' => 'sending', 'attempts' => (int) $delivery->attempts + 1, 'error_message' => null])->save();

            return true;
        }, 3);
        if (! $claimed) {
            return;
        }

        $delivery = NotificationDelivery::with('notification.recipient')->findOrFail($this->deliveryId);
        $notification = $delivery->notification;
        $orgId = $notification->organization_id;
        try {
            if ($delivery->channel === 'bot') {
                $connection = $notification->recipient->botConnections()->where('organization_id', $orgId)->where('platform', $delivery->provider)->where('status', 'active')->firstOrFail();
                $integration = OrganizationIntegration::where('organization_id', $orgId)->where('provider', 'bot_'.$delivery->provider)->where('enabled', true)->firstOrFail();
                $text = trim($notification->title."\n".$notification->body);
                $result = $bots->make($delivery->provider)->sendText($connection->external_chat_id, $text, $integration->credentials ?? []);
            } elseif ($delivery->channel === 'sms') {
                $integration = OrganizationIntegration::where('organization_id', $orgId)->where('provider', 'sms_'.$delivery->provider)->where('enabled', true)->firstOrFail();
                $recipient = $notification->recipient;
                if (! $recipient || ! $recipient->phone || ! $recipient->phone_verified_at) {
                    NotificationDelivery::whereKey($delivery->id)->where('status', 'sending')->update(['status' => 'failed', 'error_message' => 'شماره‌ی تأییدشده برای ارسال موجود نیست.', 'updated_at' => now()]);

                    return;
                }
                $result = $sms->make($delivery->provider)->send($recipient->phone, mb_substr($notification->title.': '.$notification->body, 0, 900), $integration->credentials ?? []);
            } else {
                throw new \RuntimeException('Unsupported delivery channel.');
            }
            NotificationDelivery::whereKey($delivery->id)->where('status', 'sending')->update(['status' => 'sent', 'provider_message_id' => $result['provider_message_id'] ?? null, 'sent_at' => now(), 'error_message' => null, 'updated_at' => now()]);
        } catch (Throwable $e) {
            $delivery->refresh();
            $lastAttempt = (int) $delivery->attempts >= $this->tries;
            NotificationDelivery::whereKey($delivery->id)->where('status', 'sending')->update(['status' => $lastAttempt ? 'failed' : 'retrying', 'error_message' => 'ارسال از ارائه‌دهنده ناموفق بود؛ جزئیات محرمانه حذف شدند.', 'updated_at' => now()]);
            logger()->warning('Notification provider delivery failed', ['delivery_id' => $delivery->id, 'provider' => $delivery->provider, 'exception' => get_class($e)]);
            throw new \RuntimeException('Notification provider delivery failed.');
        }
    }
}
