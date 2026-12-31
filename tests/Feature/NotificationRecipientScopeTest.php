<?php

namespace Tests\Feature;

use App\Models\LmsNotification;
use App\Models\Organization;
use App\Models\OrganizationMembership;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

class NotificationRecipientScopeTest extends TestCase
{
    use RefreshDatabase;

    private function organization(string $name): Organization
    {
        return Organization::query()->create([
            'id' => (string) Str::ulid(),
            'name' => $name,
            'slug' => Str::slug($name).'-'.Str::lower(Str::random(7)),
            'type' => 'school',
            'status' => 'active',
        ]);
    }

    private function user(string $name): User
    {
        return User::query()->create([
            'id' => (string) Str::ulid(),
            'name' => $name,
            'password' => 'test-password-with-sufficient-length',
            'status' => 'active',
            'password_change_required' => false,
        ]);
    }

    private function member(Organization $organization, User $user): void
    {
        OrganizationMembership::query()->create([
            'id' => (string) Str::ulid(),
            'organization_id' => $organization->id,
            'user_id' => $user->id,
            'role_key' => 'student',
            'permissions' => [],
            'status' => 'active',
        ]);
    }

    private function notification(Organization $organization, User $recipient, string $title): LmsNotification
    {
        return LmsNotification::query()->create([
            'id' => (string) Str::ulid(),
            'organization_id' => $organization->id,
            'recipient_id' => $recipient->id,
            'event_key' => 'test.notification',
            'title' => $title,
            'body' => 'Private notification body',
            'data' => ['private' => true],
        ]);
    }

    public function test_notification_feed_is_scoped_to_both_active_organization_and_recipient(): void
    {
        $schoolA = $this->organization('Notification School A');
        $schoolB = $this->organization('Notification School B');
        $recipient = $this->user('Notification recipient');
        $otherRecipient = $this->user('Other notification recipient');
        $this->member($schoolA, $recipient);
        $this->member($schoolB, $recipient);
        $this->member($schoolA, $otherRecipient);

        $local = $this->notification($schoolA, $recipient, 'Local notification');
        $this->notification($schoolB, $recipient, 'Other tenant notification');
        $this->notification($schoolA, $otherRecipient, 'Another user notification');

        $this->actingAs($recipient)
            ->withHeaders(['X-Organization-ID' => $schoolA->id, 'X-Organization-Role' => 'student'])
            ->getJson('/api/notifications')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $local->id)
            ->assertJsonPath('data.0.title', 'Local notification')
            ->assertJsonMissing(['title' => 'Other tenant notification'])
            ->assertJsonMissing(['title' => 'Another user notification']);
    }

    public function test_recipient_cannot_mark_another_users_or_another_tenants_notification_read(): void
    {
        $schoolA = $this->organization('Notification School A');
        $schoolB = $this->organization('Notification School B');
        $recipient = $this->user('Notification recipient');
        $otherRecipient = $this->user('Other notification recipient');
        $this->member($schoolA, $recipient);
        $this->member($schoolB, $recipient);
        $this->member($schoolA, $otherRecipient);

        $foreignTenant = $this->notification($schoolB, $recipient, 'Foreign tenant notification');
        $foreignRecipient = $this->notification($schoolA, $otherRecipient, 'Foreign recipient notification');

        $this->actingAs($recipient)
            ->withHeaders(['X-Organization-ID' => $schoolA->id, 'X-Organization-Role' => 'student'])
            ->postJson('/api/notifications/'.$foreignTenant->id.'/read')
            ->assertNotFound();
        $this->actingAs($recipient)
            ->withHeaders(['X-Organization-ID' => $schoolA->id, 'X-Organization-Role' => 'student'])
            ->postJson('/api/notifications/'.$foreignRecipient->id.'/read')
            ->assertNotFound();

        $this->assertNull($foreignTenant->fresh()->read_at);
        $this->assertNull($foreignRecipient->fresh()->read_at);
    }

    public function test_mark_read_is_idempotent_and_preserves_the_first_read_timestamp(): void
    {
        $school = $this->organization('Notification Read School');
        $recipient = $this->user('Notification recipient');
        $this->member($school, $recipient);
        $notification = $this->notification($school, $recipient, 'Read notification');
        $headers = ['X-Organization-ID' => $school->id, 'X-Organization-Role' => 'student'];

        $first = $this->actingAs($recipient)->withHeaders($headers)
            ->postJson('/api/notifications/'.$notification->id.'/read')
            ->assertOk()
            ->assertJsonPath('status', 'read');
        $firstReadAt = $first->json('read_at');
        $this->assertNotNull($firstReadAt);

        $this->travel(10)->minutes();
        $second = $this->actingAs($recipient)->withHeaders($headers)
            ->postJson('/api/notifications/'.$notification->id.'/read')
            ->assertOk()
            ->assertJsonPath('read_at', $firstReadAt);

        $this->assertSame($firstReadAt, $second->json('read_at'));
        $this->assertSame($firstReadAt, $notification->fresh()->read_at?->toISOString());
    }
}
