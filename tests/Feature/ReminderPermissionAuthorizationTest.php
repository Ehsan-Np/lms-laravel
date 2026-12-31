<?php

namespace Tests\Feature;

use App\Models\Organization;
use App\Models\OrganizationMembership;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

class ReminderPermissionAuthorizationTest extends TestCase
{
    use RefreshDatabase;

    private function user(string $name): User
    {
        return User::create([
            'id' => (string) Str::ulid(),
            'name' => $name,
            'password' => 'long-test-password',
            'status' => 'active',
            'password_change_required' => false,
        ]);
    }

    private function member(Organization $organization, User $user, array $permissions = []): OrganizationMembership
    {
        return OrganizationMembership::create([
            'id' => (string) Str::ulid(),
            'organization_id' => $organization->id,
            'user_id' => $user->id,
            'role_key' => 'staff',
            'permissions' => $permissions,
            'status' => 'active',
        ]);
    }

    public function test_reminders_manage_grants_cross_author_list_and_cancellation_only(): void
    {
        $organization = Organization::create([
            'id' => (string) Str::ulid(),
            'name' => 'Reminder permission school',
            'slug' => 'reminder-permission-'.Str::lower(Str::random(7)),
            'type' => 'school',
            'status' => 'active',
        ]);
        $manager = $this->user('Delegated reminder manager');
        $otherAuthor = $this->user('Other reminder author');
        $managerMembership = $this->member($organization, $manager);
        $this->member($organization, $otherAuthor);
        $managerHeaders = ['X-Organization-ID' => $organization->id, 'X-Organization-Role' => 'staff'];
        $otherHeaders = ['X-Organization-ID' => $organization->id, 'X-Organization-Role' => 'staff'];

        $owned = $this->actingAs($manager)->withHeaders($managerHeaders)->postJson('/api/reminders', [
            'title' => 'My reminder',
            'remind_at' => now()->addDay()->toIso8601String(),
        ])->assertCreated()->json('reminder.id');
        $foreign = $this->actingAs($otherAuthor)->withHeaders($otherHeaders)->postJson('/api/reminders', [
            'title' => 'Other reminder',
            'remind_at' => now()->addDay()->toIso8601String(),
        ])->assertCreated()->json('reminder.id');

        $this->actingAs($manager)->withHeaders($managerHeaders)->getJson('/api/reminders')
            ->assertOk()->assertJsonCount(1, 'data')->assertJsonFragment(['id' => $owned])->assertJsonMissing(['id' => $foreign]);
        $this->actingAs($manager)->withHeaders($managerHeaders)->deleteJson('/api/reminders/'.$foreign)->assertForbidden();

        $managerMembership->update(['permissions' => ['reminders.manage' => true]]);
        $this->actingAs($manager)->withHeaders($managerHeaders)->getJson('/api/reminders')
            ->assertOk()->assertJsonCount(2, 'data')->assertJsonFragment(['id' => $owned])->assertJsonFragment(['id' => $foreign]);
        $this->actingAs($manager)->withHeaders($managerHeaders)->deleteJson('/api/reminders/'.$foreign)
            ->assertOk()->assertJsonPath('status', 'cancelled');
        $this->assertDatabaseHas('reminders', ['id' => $foreign, 'status' => 'cancelled']);
    }
}
