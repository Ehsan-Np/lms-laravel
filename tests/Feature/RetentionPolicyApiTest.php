<?php

namespace Tests\Feature;

use App\Models\Organization;
use App\Models\OrganizationMembership;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

class RetentionPolicyApiTest extends TestCase
{
    use RefreshDatabase;

    private function organization(): Organization
    {
        return Organization::create([
            'id' => (string) Str::ulid(), 'name' => 'Retention policy school',
            'slug' => 'retention-'.Str::lower(Str::random(8)), 'type' => 'school', 'status' => 'active',
        ]);
    }

    private function user(string $name): User
    {
        return User::create([
            'id' => (string) Str::ulid(), 'name' => $name, 'password' => 'long-test-password',
            'status' => 'active', 'password_change_required' => false,
        ]);
    }

    private function membership(Organization $organization, User $user, string $role): void
    {
        OrganizationMembership::create([
            'id' => (string) Str::ulid(), 'organization_id' => $organization->id,
            'user_id' => $user->id, 'role_key' => $role, 'permissions' => [], 'status' => 'active',
        ]);
    }

    private function headers(Organization $organization, string $role): array
    {
        return ['X-Organization-ID' => $organization->id, 'X-Organization-Role' => $role];
    }

    public function test_school_manager_can_approve_or_disable_a_bounded_retention_policy(): void
    {
        $organization = $this->organization();
        $manager = $this->user('Retention manager');
        $this->membership($organization, $manager, 'school_manager');
        $headers = $this->headers($organization, 'school_manager');

        $this->actingAs($manager)->withHeaders($headers)->getJson('/api/admin/privacy/retention-policy')
            ->assertOk()->assertJsonPath('policy.configured', false)
            ->assertJsonPath('policy.approved_for_permanent_deletion', false);
        $payload = [
            'family_documents_days' => 90, 'deleted_messages_days' => 180,
            'approved_for_permanent_deletion' => true,
        ];
        $this->actingAs($manager)->withHeaders($headers)->putJson('/api/admin/privacy/retention-policy', $payload)
            ->assertOk()->assertJsonPath('policy.approved_for_permanent_deletion', true)
            ->assertJsonPath('policy.family_documents_days', 90);
        $this->assertDatabaseHas('organization_retention_policies', [
            'organization_id' => $organization->id, 'approved_for_permanent_deletion' => true,
            'family_documents_days' => 90, 'deleted_messages_days' => 180,
        ]);

        $this->actingAs($manager)->withHeaders($headers)->putJson('/api/admin/privacy/retention-policy', [
            'family_documents_days' => null, 'deleted_messages_days' => null,
            'approved_for_permanent_deletion' => true,
        ])->assertUnprocessable();

        $this->actingAs($manager)->withHeaders($headers)->putJson('/api/admin/privacy/retention-policy', [
            'family_documents_days' => null, 'deleted_messages_days' => null,
            'approved_for_permanent_deletion' => false,
        ])->assertOk()->assertJsonPath('policy.approved_for_permanent_deletion', false);
        $this->assertDatabaseHas('audit_events', ['organization_id' => $organization->id, 'event_key' => 'privacy.retention_policy.updated']);
    }

    public function test_retention_policy_is_not_visible_or_mutable_to_regular_staff(): void
    {
        $organization = $this->organization();
        $staff = $this->user('Retention staff');
        $this->membership($organization, $staff, 'staff');
        $headers = $this->headers($organization, 'staff');

        $this->actingAs($staff)->withHeaders($headers)->getJson('/api/admin/privacy/retention-policy')->assertForbidden();
        $this->actingAs($staff)->withHeaders($headers)->putJson('/api/admin/privacy/retention-policy', [
            'family_documents_days' => 30, 'deleted_messages_days' => null,
            'approved_for_permanent_deletion' => true,
        ])->assertForbidden();
    }
}
