<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\NotificationRule;
use App\Models\OrganizationIntegration;
use App\Services\AuditLogger;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class NotificationSettingsController extends Controller
{
    public function index(Request $request)
    {
        $org = $request->attributes->get('organization');
        $user = $request->user();
        $membership = $request->attributes->get('membership');
        $admin = $user->is_platform_admin || in_array($membership?->role_key, ['organization_admin', 'school_manager'], true);
        $canReadRules = $admin || ($membership?->hasPermission('notifications.manage') ?? false);
        $canReadIntegrations = $admin || ($membership?->hasPermission('integrations.manage') ?? false);
        abort_unless($canReadRules || $canReadIntegrations, 403);

        return response()->json(['rules' => $canReadRules ? NotificationRule::where('organization_id', $org->id)->get() : [], 'integrations' => $canReadIntegrations ? OrganizationIntegration::where('organization_id', $org->id)->get(['id', 'provider', 'enabled', 'last_tested_at', 'last_test_status']) : []]);
    }

    public function saveRule(Request $request, AuditLogger $audit)
    {
        $org = $request->attributes->get('organization');
        $this->authorizeAdmin($request, 'notifications.manage');
        $data = $request->validate([
            'event_key' => 'required|string|max:100', 'audience' => 'required|in:guardian,student,teacher,staff,user',
            'channels' => 'required|array|min:1', 'channels.*' => 'in:in_app,bot,sms', 'enabled' => 'sometimes|boolean', 'sms_fallback' => 'sometimes|boolean', 'immediate' => 'sometimes|boolean', 'defer_minutes' => 'required_if:immediate,false|nullable|integer|min:1|max:1440', 'title_template' => 'sometimes|nullable|string|max:160', 'body_template' => 'sometimes|nullable|string|max:2000',
        ]);
        $allowedTokens = ['student_name', 'school_name', 'date', 'classroom', 'count', 'threshold'];
        foreach (['title_template', 'body_template'] as $templateField) {
            $template = $data[$templateField] ?? '';
            preg_match_all('/\\{[^}]*\\}/', $template, $matches);
            foreach ($matches[0] as $placeholder) {
                abort_unless(preg_match('/^\\{([a-z_]+)\\}$/', $placeholder, $tokenMatch) === 1, 422, 'ساختار متغیر قالب اعلان معتبر نیست.');
                abort_unless(in_array($tokenMatch[1], $allowedTokens, true), 422, 'قالب اعلان شامل متغیر پشتیبانی‌نشده است.');
            }
            $remainder = preg_replace('/\\{[a-z_]+\\}/', '', $template);
            abort_if(str_contains($remainder, '{') || str_contains($remainder, '}'), 422, 'قالب اعلان دارای آکولاد ناقص است.');
        }
        $rule = DB::transaction(function () use ($org, $data, $audit) {
            $rule = NotificationRule::where('organization_id', $org->id)->where('event_key', $data['event_key'])->where('audience', $data['audience'])->lockForUpdate()->first();
            if (! $rule) {
                $rule = new NotificationRule(['id' => (string) Str::ulid(), 'organization_id' => $org->id, 'event_key' => $data['event_key'], 'audience' => $data['audience']]);
            }$rule->fill($data)->save();
            $audit->record('notification.rule_saved', $org->id, $rule, ['audience' => $rule->audience, 'enabled' => $rule->enabled, 'channels' => $rule->channels]);

            return $rule->fresh();
        }, 3);

        return response()->json(['rule' => $rule]);
    }

    public function saveIntegration(Request $request, string $provider, AuditLogger $audit)
    {
        $org = $request->attributes->get('organization');
        $this->authorizeAdmin($request, 'integrations.manage');
        abort_unless(in_array($provider, ['payment_zibal', 'payment_zarinpal', 'sms_kavenegar', 'sms_melipayamak', 'bot_telegram', 'bot_bale', 'bot_eitaa', 'bot_rubika'], true), 404);
        $data = $request->validate(['enabled' => 'required|boolean', 'credentials' => 'required|array', 'settings' => 'sometimes|array']);
        if ($data['enabled']) {
            $requiredKeys = match ($provider) {
                'payment_zibal' => ['merchant'], 'payment_zarinpal' => ['merchant_id'],
                'sms_kavenegar' => ['api_key', 'verify_template'], 'sms_melipayamak' => ['username', 'password', 'sender', 'otp_body_id'],
                default => ['bot_token', 'webhook_secret'],
            };
            foreach ($requiredKeys as $key) {
                abort_if(! is_string(data_get($data['credentials'], $key)) || trim(data_get($data['credentials'], $key)) === '', 422, "تنظیمات {$key} برای فعال‌سازی این سرویس اجباری است.");
            }
        }
        $integration = DB::transaction(function () use ($org, $provider, $data, $audit) {
            $integration = OrganizationIntegration::where('organization_id', $org->id)->where('provider', $provider)->lockForUpdate()->first();
            if (! $integration) {
                $integration = new OrganizationIntegration(['id' => (string) Str::ulid(), 'organization_id' => $org->id, 'provider' => $provider]);
            }$integration->fill(['enabled' => $data['enabled'], 'credentials' => $data['credentials'], 'settings' => $data['settings'] ?? []])->save();
            $audit->record('integration.credentials_updated', $org->id, $integration, ['provider' => $provider, 'enabled' => $integration->enabled]);

            return $integration->fresh();
        }, 3);

        return response()->json(['provider' => $integration->provider, 'enabled' => $integration->enabled, 'message' => 'تنظیمات به‌صورت رمزگذاری‌شده ذخیره شد.']);
    }

    private function authorizeAdmin(Request $request, string $permission): void
    {
        $user = $request->user();
        $membership = $request->attributes->get('membership');
        abort_unless($user->is_platform_admin || in_array($membership?->role_key, ['organization_admin', 'school_manager'], true) || ($membership?->hasPermission($permission) ?? false), 403);
    }
}
