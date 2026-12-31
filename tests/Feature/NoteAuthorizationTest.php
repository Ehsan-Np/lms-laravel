<?php

namespace Tests\Feature;

use App\Models\Organization;
use App\Models\OrganizationMembership;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

class NoteAuthorizationTest extends TestCase
{
    use RefreshDatabase;

    public function test_notes_manage_grants_access_to_shared_staff_notes_but_not_without_permission(): void
    {
        $organization = Organization::create(['id' => (string) Str::ulid(), 'name' => 'Delegated note school', 'slug' => 'delegated-notes-'.Str::lower(Str::random(7)), 'type' => 'school', 'status' => 'active']);
        $teacher = User::create(['id' => (string) Str::ulid(), 'name' => 'Note author', 'password' => 'long-test-password', 'status' => 'active', 'password_change_required' => false]);
        $delegate = User::create(['id' => (string) Str::ulid(), 'name' => 'Note delegate', 'password' => 'long-test-password', 'status' => 'active', 'password_change_required' => false]);
        OrganizationMembership::create(['id' => (string) Str::ulid(), 'organization_id' => $organization->id, 'user_id' => $teacher->id, 'role_key' => 'teacher', 'permissions' => [], 'status' => 'active']);
        $delegateMembership = OrganizationMembership::create(['id' => (string) Str::ulid(), 'organization_id' => $organization->id, 'user_id' => $delegate->id, 'role_key' => 'staff', 'permissions' => [], 'status' => 'active']);
        $teacherHeaders = ['X-Organization-ID' => $organization->id, 'X-Organization-Role' => 'teacher'];
        $staffHeaders = ['X-Organization-ID' => $organization->id, 'X-Organization-Role' => 'staff'];
        $note = $this->actingAs($teacher)->withHeaders($teacherHeaders)->postJson('/api/notes', ['body' => 'Staff-only safeguarding context', 'visibility' => 'staff'])->assertCreated()->json('note');
        $this->actingAs($delegate)->withHeaders($staffHeaders)->getJson('/api/notes')->assertOk()->assertJsonMissing(['id' => $note['id']]);
        $this->actingAs($delegate)->withHeaders($staffHeaders)->deleteJson('/api/notes/'.$note['id'])->assertForbidden();
        $delegateMembership->update(['permissions' => ['notes.manage' => true]]);
        $this->actingAs($delegate)->withHeaders($staffHeaders)->getJson('/api/notes')->assertOk()->assertJsonFragment(['id' => $note['id']]);
        $this->actingAs($delegate)->withHeaders($staffHeaders)->deleteJson('/api/notes/'.$note['id'])->assertOk()->assertJsonPath('status', 'deleted');
    }

    public function test_non_manager_cannot_publish_a_global_staff_or_guardian_note_but_can_create_private_note(): void
    {
        $organization = Organization::create([
            'id' => (string) Str::ulid(),
            'name' => 'Notes authorization school',
            'slug' => 'notes-'.Str::lower(Str::random(8)),
            'type' => 'school',
            'status' => 'active',
        ]);
        $staff = User::create([
            'id' => (string) Str::ulid(),
            'name' => 'Regular staff member',
            'password' => 'long-test-password',
            'status' => 'active',
            'password_change_required' => false,
        ]);
        OrganizationMembership::create([
            'id' => (string) Str::ulid(),
            'organization_id' => $organization->id,
            'user_id' => $staff->id,
            'role_key' => 'staff',
            'permissions' => [],
            'status' => 'active',
        ]);
        $headers = ['X-Organization-ID' => $organization->id, 'X-Organization-Role' => 'staff'];

        $this->actingAs($staff)->withHeaders($headers)
            ->postJson('/api/notes', ['body' => 'Visible to all staff', 'visibility' => 'staff'])
            ->assertForbidden();
        $this->assertDatabaseMissing('notes', ['organization_id' => $organization->id, 'body' => 'Visible to all staff']);

        $this->actingAs($staff)->withHeaders($headers)
            ->postJson('/api/notes', ['body' => 'Visible to guardians', 'visibility' => 'guardian'])
            ->assertForbidden();
        $this->assertDatabaseMissing('notes', ['organization_id' => $organization->id, 'body' => 'Visible to guardians']);

        $this->actingAs($staff)->withHeaders($headers)
            ->postJson('/api/notes', ['body' => 'Private personal note', 'visibility' => 'private'])
            ->assertCreated();
        $this->assertDatabaseHas('notes', ['organization_id' => $organization->id, 'author_id' => $staff->id, 'body' => 'Private personal note', 'visibility' => 'private']);
    }
}
