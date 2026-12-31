<?php

namespace App\Services;

use App\Jobs\DeliverNotification;
use App\Models\LmsNotification;
use App\Models\NotificationDelivery;
use App\Models\NotificationRule;
use App\Models\Organization;
use App\Models\User;
use Illuminate\Support\Str;

class NotificationDispatcher
{
    public function notify(User $recipient, ?Organization $organization, string $eventKey, string $title, string $body, array $data = [], string $audience = 'user', ?array $forcedChannels = null): LmsNotification
    {
        $rule = $organization
            ? NotificationRule::query()->where('organization_id', $organization->id)->where('event_key', $eventKey)->where('audience', $audience)->first()
            : null;
        $title = $this->renderTemplate($rule?->title_template, $title, $data, $organization);
        $body = $this->renderTemplate($rule?->body_template, $body, $data, $organization);
        $notification = LmsNotification::create([
            'id' => (string) Str::ulid(), 'organization_id' => $organization?->id, 'recipient_id' => $recipient->id,
            'event_key' => $eventKey, 'title' => $title, 'body' => $body, 'data' => $data,
        ]);
        if (! $organization) {
            return $notification;
        }

        $channels = $forcedChannels ?? (($rule?->enabled ?? false) ? ($rule->channels ?? ['in_app']) : ['in_app']);
        $channels = array_values(array_diff($channels, ['in_app']));
        $deferMinutes = ($rule?->enabled && ! $rule->immediate) ? max(1, (int) $rule->defer_minutes) : 0;
        $bot = $recipient->botConnections()->where('organization_id', $organization->id)->where('status', 'active')->first();
        $smsIntegrations = $organization->integrations()->where('enabled', true)->whereIn('provider', ['sms_'.config('lms.default_sms'), 'sms_kavenegar', 'sms_melipayamak'])->get();
        $smsIntegration = $smsIntegrations->firstWhere('provider', 'sms_'.config('lms.default_sms')) ?? $smsIntegrations->first();
        $smsProvider = $smsIntegration ? str_replace('sms_', '', $smsIntegration->provider) : null;
        $hasSmsRoute = $recipient->phone && $recipient->phone_verified_at && $smsProvider && in_array('sms', $channels, true);

        $smsQueued = false;
        foreach ($channels as $channel) {
            if ($channel === 'bot') {
                if ($bot) {
                    $this->queue($notification, 'bot', $bot->platform, $bot->external_chat_id, $deferMinutes);
                } elseif ($rule?->enabled && $rule->sms_fallback && $recipient->phone && $recipient->phone_verified_at && $smsProvider) {
                    $this->queue($notification, 'sms', $smsProvider, $recipient->phone, $deferMinutes);
                    $smsQueued = true;
                }
            } elseif ($channel === 'sms' && $hasSmsRoute && ! $smsQueued) {
                $this->queue($notification, 'sms', $smsProvider, $recipient->phone, $deferMinutes);
                $smsQueued = true;
            }
        }

        return $notification;
    }

    private function renderTemplate(?string $template, string $fallback, array $data, ?Organization $organization): string
    {
        if ($template === null || trim($template) === '') {
            return $fallback;
        }
        $values = [
            'student_name' => (string) ($data['student_name'] ?? ''),
            'school_name' => (string) ($organization?->name ?? ''),
            'date' => (string) ($data['date'] ?? $data['attendance_date'] ?? $data['incident_date'] ?? ''),
            'classroom' => (string) ($data['classroom'] ?? $data['classroom_name'] ?? ''),
            'count' => (string) ($data['weighted_total'] ?? $data['absent_count'] ?? $data['count'] ?? ''),
            'threshold' => (string) ($data['threshold'] ?? ''),
        ];
        $rendered = preg_replace_callback('/\\{([a-z_]+)\\}/', fn (array $match) => $values[$match[1]] ?? '', $template);

        return trim((string) $rendered) !== '' ? trim((string) $rendered) : $fallback;
    }

    private function queue(LmsNotification $notification, string $channel, string $provider, string $destination, int $deferMinutes = 0): void
    {
        $delivery = NotificationDelivery::create([
            'id' => (string) Str::ulid(), 'notification_id' => $notification->id, 'channel' => $channel, 'provider' => $provider,
            'destination_hash' => hash_hmac('sha256', $destination, (string) config('app.key')), 'status' => 'queued',
        ]);
        $pending = DeliverNotification::dispatch($delivery->id)->onQueue('notifications');
        if ($deferMinutes > 0) {
            $pending->delay(now()->addMinutes($deferMinutes));
        }$pending->afterCommit();
    }
}
