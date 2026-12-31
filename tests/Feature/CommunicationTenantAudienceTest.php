<?php

namespace Tests\Feature;

use App\Models\Conversation;
use App\Models\LmsNotification;
use App\Models\NotificationRule;
use App\Models\Organization;
use App\Models\OrganizationIntegration;
use App\Models\OrganizationMembership;
use App\Models\Student;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\TestCase;

class CommunicationTenantAudienceTest extends TestCase
{
    use RefreshDatabase;

    private function organization(string $name): Organization
    {
        return Organization::create([
            'id' => (string) Str::ulid(),
            'name' => $name,
            'slug' => Str::slug($name).'-'.Str::lower(Str::random(7)),
            'type' => 'school',
            'status' => 'active',
        ]);
    }

    private function user(string $name, ?string $phone = null): User
    {
        return User::create([
            'id' => (string) Str::ulid(),
            'name' => $name,
            'phone' => $phone,
            'phone_verified_at' => $phone ? now() : null,
            'password' => 'long-test-password',
            'status' => 'active',
            'password_change_required' => false,
        ]);
    }

    private function membership(Organization $organization, User $user, string $role): void
    {
        OrganizationMembership::create([
            'id' => (string) Str::ulid(),
            'organization_id' => $organization->id,
            'user_id' => $user->id,
            'role_key' => $role,
            'permissions' => [],
            'status' => 'active',
        ]);
    }

    public function test_message_notification_audience_uses_the_selected_organization_not_another_tenant_role(): void
    {
        Queue::fake();
        $organization = $this->organization('Message source school');
        $otherOrganization = $this->organization('Other student school');
        $sender = $this->user('Teacher');
        $recipient = $this->user('Shared user', '09123456789');
        $this->membership($organization, $sender, 'teacher');
        $this->membership($organization, $recipient, 'staff');
        $this->membership($otherOrganization, $recipient, 'student');
        Student::create([
            'id' => (string) Str::ulid(),
            'organization_id' => $otherOrganization->id,
            'user_id' => $recipient->id,
            'student_number' => 'OTHER-'.Str::upper(Str::random(6)),
            'first_name' => 'Shared',
            'last_name' => 'User',
            'registration_status' => 'active',
        ]);

        NotificationRule::create([
            'id' => (string) Str::ulid(),
            'organization_id' => $organization->id,
            'event_key' => 'chat.message',
            'audience' => 'user',
            'channels' => ['sms'],
            'enabled' => true,
            'sms_fallback' => false,
            'immediate' => true,
        ]);
        OrganizationIntegration::create([
            'id' => (string) Str::ulid(),
            'organization_id' => $organization->id,
            'provider' => 'sms_kavenegar',
            'credentials' => ['api_key' => 'test-key', 'verify_template' => 'test-template'],
            'enabled' => true,
        ]);

        $conversation = Conversation::create([
            'id' => (string) Str::ulid(),
            'organization_id' => $organization->id,
            'type' => 'group',
            'title' => 'Tenant audience test',
            'created_by' => $sender->id,
        ]);
        $conversation->members()->attach($sender->id, ['member_role' => 'owner']);
        $conversation->members()->attach($recipient->id, ['member_role' => 'member']);

        $headers = ['X-Organization-ID' => $organization->id, 'X-Organization-Role' => 'teacher'];
        $this->actingAs($sender)->withHeaders($headers)
            ->postJson('/api/conversations/'.$conversation->id.'/messages', ['body' => 'Tenant-specific notification'])
            ->assertCreated();

        $notification = LmsNotification::where('organization_id', $organization->id)
            ->where('recipient_id', $recipient->id)
            ->where('event_key', 'chat.message')
            ->firstOrFail();
        $this->assertDatabaseHas('notification_deliveries', [
            'notification_id' => $notification->id,
            'channel' => 'sms',
            'provider' => 'kavenegar',
        ]);
    }
}
