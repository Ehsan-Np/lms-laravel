<?php

namespace Tests\Feature;

use App\Models\AuditEvent;
use App\Models\NotificationRule;
use App\Models\Organization;
use App\Models\OrganizationIntegration;
use App\Models\OrganizationMembership;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

class NotificationSettingsAuthorizationTest extends TestCase
{
    use RefreshDatabase;

    private function setupContext(array $permissions = []): array
    {
        $org = Organization::create(['id' => (string) Str::ulid(), 'name' => 'Settings school', 'slug' => 'settings-'.Str::lower(Str::random(7)), 'type' => 'school', 'status' => 'active']);
        $user = User::create(['id' => (string) Str::ulid(), 'name' => 'Staff', 'password' => 'long-test-password', 'status' => 'active', 'password_change_required' => false]);
        OrganizationMembership::create(['id' => (string) Str::ulid(), 'organization_id' => $org->id, 'user_id' => $user->id, 'role_key' => 'teacher', 'permissions' => $permissions, 'status' => 'active']);
        $headers = ['X-Organization-ID' => $org->id, 'X-Organization-Role' => 'teacher'];

        return [$org, $user, $headers];
    }

    public function test_unprivileged_member_cannot_read_notification_configuration(): void
    {
        [$org,$user,$headers] = $this->setupContext();
        NotificationRule::create(['id' => (string) Str::ulid(), 'organization_id' => $org->id, 'event_key' => 'attendance.absent', 'audience' => 'guardian', 'channels' => ['in_app'], 'enabled' => true]);
        OrganizationIntegration::create(['id' => (string) Str::ulid(), 'organization_id' => $org->id, 'provider' => 'bot_telegram', 'credentials' => ['bot_token' => 'secret-token', 'webhook_secret' => 'secret-secret'], 'enabled' => true]);
        $this->actingAs($user)->withHeaders($headers)->getJson('/api/admin/notification-settings')->assertForbidden();
    }

    public function test_permissions_receive_only_the_configuration_they_can_manage_and_never_credentials(): void
    {
        [$org,$user,$headers] = $this->setupContext(['notifications.manage' => true]);
        NotificationRule::create(['id' => (string) Str::ulid(), 'organization_id' => $org->id, 'event_key' => 'attendance.absent', 'audience' => 'guardian', 'channels' => ['in_app'], 'enabled' => true]);
        OrganizationIntegration::create(['id' => (string) Str::ulid(), 'organization_id' => $org->id, 'provider' => 'bot_telegram', 'credentials' => ['bot_token' => 'secret-token', 'webhook_secret' => 'secret-secret'], 'enabled' => true]);
        $response = $this->actingAs($user)->withHeaders($headers)->getJson('/api/admin/notification-settings')->assertOk()->assertJsonCount(1, 'rules')->assertJsonCount(0, 'integrations');
        $this->assertStringNotContainsString('secret-token', $response->getContent());
        $membership = $user->memberships()->firstOrFail();
        $membership->update(['permissions' => ['integrations.manage' => true]]);
        $response = $this->actingAs($user)->withHeaders($headers)->getJson('/api/admin/notification-settings')->assertOk()->assertJsonCount(0, 'rules')->assertJsonCount(1, 'integrations');
        $this->assertStringNotContainsString('secret-token', $response->getContent());
        $this->assertStringNotContainsString('secret-secret', $response->getContent());
        $this->actingAs($user)->withHeaders($headers)->putJson('/api/admin/notification-rules', ['event_key' => 'exam.published', 'audience' => 'guardian', 'channels' => ['in_app'], 'enabled' => true])->assertForbidden();
        $membership->update(['permissions' => ['notifications.manage' => true]]);
        $this->actingAs($user)->withHeaders($headers)->putJson('/api/admin/notification-rules', ['event_key' => 'exam.published', 'audience' => 'guardian', 'channels' => ['in_app'], 'enabled' => true])->assertOk();
        $membership->update(['permissions' => ['integrations.manage' => true]]);
        $integrationResponse = $this->actingAs($user)->withHeaders($headers)->putJson('/api/admin/integrations/bot_bale', ['enabled' => true, 'credentials' => ['bot_token' => 'new-secret-token', 'webhook_secret' => 'new-secret-secret']])->assertOk();
        $this->assertArrayNotHasKey('credentials', $integrationResponse->json());
        $this->assertStringNotContainsString('new-secret-token', $integrationResponse->getContent());
        $this->assertDatabaseHas('organization_integrations', ['organization_id' => $org->id, 'provider' => 'bot_bale', 'enabled' => true]);
        $this->assertDatabaseHas('audit_events', ['organization_id' => $org->id, 'event_key' => 'integration.credentials_updated']);
        $auditEvent = AuditEvent::where('organization_id', $org->id)->where('event_key', 'integration.credentials_updated')->firstOrFail();
        $this->assertStringNotContainsString('new-secret-token', json_encode($auditEvent->metadata));
        $this->assertStringNotContainsString('new-secret-secret', json_encode($auditEvent->metadata));
    }
}
