<?php

namespace Tests\Feature;

use App\Models\AttendanceStatusDefinition;
use App\Models\Organization;
use App\Models\OrganizationMembership;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

class AttendanceStatusDefinitionApiTest extends TestCase
{
    use RefreshDatabase;

    private function organization(string $name): Organization
    {
        return Organization::create([
            'id' => (string) Str::ulid(), 'name' => $name,
            'slug' => Str::slug($name).'-'.Str::lower(Str::random(6)),
            'type' => 'school', 'status' => 'active',
        ]);
    }

    private function user(string $name): User
    {
        return User::create([
            'id' => (string) Str::ulid(), 'name' => $name,
            'password' => 'long-test-password', 'status' => 'active',
            'password_change_required' => false,
        ]);
    }

    private function membership(Organization $organization, User $user, string $role, array $permissions = []): void
    {
        OrganizationMembership::create([
            'id' => (string) Str::ulid(), 'organization_id' => $organization->id,
            'user_id' => $user->id, 'role_key' => $role,
            'permissions' => $permissions, 'status' => 'active',
        ]);
    }

    private function headers(Organization $organization, string $role): array
    {
        return ['X-Organization-ID' => $organization->id, 'X-Organization-Role' => $role];
    }

    public function test_manager_can_create_list_and_retire_immutable_status_definitions(): void
    {
        $organization = $this->organization('Attendance status school');
        $manager = $this->user('Attendance status manager');
        $this->membership($organization, $manager, 'school_manager');
        $headers = $this->headers($organization, 'school_manager');
        $payload = [
            'code' => 'custom_medical', 'label' => 'Medical leave', 'classification' => 'excused',
            'counts_as_opportunity' => true, 'effective_from' => '2026-01-01',
        ];

        $created = $this->actingAs($manager)->withHeaders($headers)
            ->postJson('/api/admin/attendance/status-definitions', $payload)
            ->assertCreated()->assertJsonPath('status_definition.code', 'custom_medical')
            ->assertJsonPath('status_definition.classification', 'excused');
        $id = $created->json('status_definition.id');

        $this->actingAs($manager)->withHeaders($headers)
            ->postJson('/api/admin/attendance/status-definitions', $payload)->assertStatus(409);
        $this->actingAs($manager)->withHeaders($headers)
            ->getJson('/api/admin/attendance/status-definitions?date=2026-12-18')->assertOk()
            ->assertJsonFragment(['code' => 'custom_medical']);
        $this->actingAs($manager)->withHeaders($headers)
            ->patchJson("/api/admin/attendance/status-definitions/{$id}/retire")->assertOk()
            ->assertJsonPath('status_definition.status', 'retired');
        $this->assertDatabaseHas('audit_events', ['organization_id' => $organization->id, 'event_key' => 'attendance.status_definition.created']);
        $this->assertDatabaseHas('audit_events', ['organization_id' => $organization->id, 'event_key' => 'attendance.status_definition.retired']);
    }

    public function test_status_definitions_are_tenant_scoped_and_only_view_permission_can_read(): void
    {
        $organization = $this->organization('Status school one');
        $otherOrganization = $this->organization('Status school two');
        $viewer = $this->user('Attendance viewer');
        $teacher = $this->user('Attendance teacher');
        $this->membership($organization, $viewer, 'staff', ['attendance.view' => true]);
        $this->membership($organization, $teacher, 'teacher');
        AttendanceStatusDefinition::create([
            'id' => (string) Str::ulid(), 'organization_id' => $otherOrganization->id,
            'code' => 'custom_other', 'label' => 'Other tenant', 'classification' => 'neutral',
            'counts_as_opportunity' => false, 'effective_from' => '2026-01-01', 'status' => 'active',
        ]);

        $this->actingAs($viewer)->withHeaders($this->headers($organization, 'staff'))
            ->getJson('/api/admin/attendance/status-definitions')->assertOk()->assertJsonMissing(['code' => 'custom_other']);
        $this->actingAs($teacher)->withHeaders($this->headers($organization, 'teacher'))
            ->postJson('/api/admin/attendance/status-definitions', [
                'code' => 'custom_late', 'label' => 'Custom late', 'classification' => 'late',
                'counts_as_opportunity' => true, 'effective_from' => '2026-01-01',
            ])->assertForbidden();
    }
}
