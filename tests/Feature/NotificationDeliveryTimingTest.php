<?php

namespace Tests\Feature;

use App\Jobs\DeliverNotification;
use App\Models\NotificationDelivery;
use App\Models\NotificationRule;
use App\Models\Organization;
use App\Models\OrganizationIntegration;
use App\Models\OrganizationMembership;
use App\Models\User;
use App\Services\NotificationDispatcher;
use App\Services\Notifications\Bots\BotGatewayFactory;
use App\Services\Notifications\Sms\SmsGatewayFactory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\TestCase;

class NotificationDeliveryTimingTest extends TestCase
{
    use RefreshDatabase;

    public function test_non_immediate_rule_requires_a_bounded_delay(): void
    {
        $org = Organization::create(['id' => (string) Str::ulid(), 'name' => 'Rule school', 'slug' => 'rule-'.Str::lower(Str::random(7)), 'type' => 'school', 'status' => 'active']);
        $admin = User::create(['id' => (string) Str::ulid(), 'name' => 'School manager', 'password' => 'long-test-password', 'status' => 'active', 'password_change_required' => false]);
        OrganizationMembership::create(['id' => (string) Str::ulid(), 'organization_id' => $org->id, 'user_id' => $admin->id, 'role_key' => 'school_manager', 'permissions' => [], 'status' => 'active']);
        $headers = ['X-Organization-ID' => $org->id, 'X-Organization-Role' => 'school_manager'];
        $base = ['event_key' => 'notice.test', 'audience' => 'guardian', 'channels' => ['in_app'], 'enabled' => true, 'immediate' => false];
        $this->actingAs($admin)->withHeaders($headers)->putJson('/api/admin/notification-rules', $base)->assertUnprocessable();
        $this->actingAs($admin)->withHeaders($headers)->putJson('/api/admin/notification-rules', $base + ['defer_minutes' => 1440])->assertOk();
        $this->actingAs($admin)->withHeaders($headers)->putJson('/api/admin/notification-rules', array_merge($base, ['defer_minutes' => 1441]))->assertUnprocessable();
    }

    public function test_non_immediate_rule_delays_external_delivery_by_its_configured_minutes(): void
    {
        Queue::fake();
        $org = Organization::create(['id' => (string) Str::ulid(), 'name' => 'Notification school', 'slug' => 'notify-'.Str::lower(Str::random(7)), 'type' => 'school', 'status' => 'active']);
        $user = User::create(['id' => (string) Str::ulid(), 'name' => 'Recipient', 'phone' => '+15555550123', 'phone_verified_at' => now(), 'password' => 'long-test-password', 'status' => 'active', 'password_change_required' => false]);
        OrganizationIntegration::create(['id' => (string) Str::ulid(), 'organization_id' => $org->id, 'provider' => 'sms_kavenegar', 'credentials' => ['api_key' => 'test-key', 'verify_template' => 'test'], 'enabled' => true]);
        NotificationRule::create(['id' => (string) Str::ulid(), 'organization_id' => $org->id, 'event_key' => 'test.deferred', 'audience' => 'user', 'channels' => ['sms'], 'enabled' => true, 'immediate' => false, 'defer_minutes' => 12]);
        NotificationRule::create(['id' => (string) Str::ulid(), 'organization_id' => $org->id, 'event_key' => 'test.immediate', 'audience' => 'user', 'channels' => ['sms'], 'enabled' => true, 'immediate' => true, 'defer_minutes' => 12]);
        $dispatcher = app(NotificationDispatcher::class);
        $dispatcher->notify($user, $org, 'test.deferred', 'Deferred', 'Body');
        $dispatcher->notify($user, $org, 'test.immediate', 'Immediate', 'Body');
        Queue::assertPushed(DeliverNotification::class, 2);
        Queue::assertPushed(DeliverNotification::class, fn (DeliverNotification $job) => $job->delay !== null);
        Queue::assertPushed(DeliverNotification::class, fn (DeliverNotification $job) => $job->delay === null);
    }

    public function test_unverified_phone_never_queues_sms_delivery(): void
    {
        Queue::fake();
        $org = Organization::create(['id' => (string) Str::ulid(), 'name' => 'Unverified SMS school', 'slug' => 'unverified-sms-'.Str::lower(Str::random(7)), 'type' => 'school', 'status' => 'active']);
        $user = User::create(['id' => (string) Str::ulid(), 'name' => 'Unverified recipient', 'phone' => '+15555550123', 'password' => 'long-test-password', 'status' => 'active', 'password_change_required' => false]);
        OrganizationIntegration::create(['id' => (string) Str::ulid(), 'organization_id' => $org->id, 'provider' => 'sms_kavenegar', 'credentials' => ['api_key' => 'test-key'], 'enabled' => true]);
        $notification = app(NotificationDispatcher::class)->notify($user, $org, 'test.unverified', 'Sensitive title', 'Sensitive body', [], 'user', ['sms']);
        $this->assertDatabaseHas('lms_notifications', ['id' => $notification->id, 'recipient_id' => $user->id]);
        $this->assertDatabaseMissing('notification_deliveries', ['notification_id' => $notification->id, 'channel' => 'sms']);
        Queue::assertNotPushed(DeliverNotification::class);
    }

    public function test_delivery_rechecks_phone_verification_before_sending_a_queued_sms(): void
    {
        Queue::fake();
        $org = Organization::create(['id' => (string) Str::ulid(), 'name' => 'Phone revocation school', 'slug' => 'phone-revocation-'.Str::lower(Str::random(7)), 'type' => 'school', 'status' => 'active']);
        $user = User::create(['id' => (string) Str::ulid(), 'name' => 'Verified recipient', 'phone' => '+15555550123', 'phone_verified_at' => now(), 'password' => 'long-test-password', 'status' => 'active', 'password_change_required' => false]);
        OrganizationIntegration::create(['id' => (string) Str::ulid(), 'organization_id' => $org->id, 'provider' => 'sms_kavenegar', 'credentials' => ['api_key' => 'test-key'], 'enabled' => true]);
        app(NotificationDispatcher::class)->notify($user, $org, 'test.revoked', 'Sensitive title', 'Sensitive body', [], 'user', ['sms']);
        $delivery = NotificationDelivery::firstOrFail();
        $user->forceFill(['phone_verified_at' => null])->save();
        Http::fake();
        (new DeliverNotification($delivery->id))->handle(app(BotGatewayFactory::class), app(SmsGatewayFactory::class));
        $this->assertDatabaseHas('notification_deliveries', ['id' => $delivery->id, 'status' => 'failed']);
        Http::assertNothingSent();
    }
}
