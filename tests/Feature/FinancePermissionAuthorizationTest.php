<?php

namespace Tests\Feature;

use App\Models\Organization;
use App\Models\OrganizationMembership;
use App\Models\Student;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

class FinancePermissionAuthorizationTest extends TestCase
{
    use RefreshDatabase;

    public function test_finance_manage_can_create_invoices_but_does_not_grant_finance_read_all(): void
    {
        $organization = Organization::create([
            'id' => (string) Str::ulid(),
            'name' => 'Finance permission school',
            'slug' => 'finance-permission-'.Str::lower(Str::random(7)),
            'type' => 'school',
            'status' => 'active',
        ]);
        $actor = User::create(['id' => (string) Str::ulid(), 'name' => 'Finance delegate', 'password' => 'long-test-password', 'status' => 'active', 'password_change_required' => false]);
        $studentUser = User::create(['id' => (string) Str::ulid(), 'name' => 'Unrelated student', 'password' => 'long-test-password', 'status' => 'active', 'password_change_required' => false]);
        $membership = OrganizationMembership::create(['id' => (string) Str::ulid(), 'organization_id' => $organization->id, 'user_id' => $actor->id, 'role_key' => 'staff', 'permissions' => [], 'status' => 'active']);
        OrganizationMembership::create(['id' => (string) Str::ulid(), 'organization_id' => $organization->id, 'user_id' => $studentUser->id, 'role_key' => 'student', 'permissions' => [], 'status' => 'active']);
        $student = Student::create(['id' => (string) Str::ulid(), 'organization_id' => $organization->id, 'user_id' => $studentUser->id, 'student_number' => 'FINANCE-SCOPE-1', 'first_name' => 'Unrelated', 'last_name' => 'Student', 'registration_status' => 'active']);
        $headers = ['X-Organization-ID' => $organization->id, 'X-Organization-Role' => 'staff'];
        $payload = ['student_id' => $student->id, 'title' => 'Tuition', 'amount_rial' => 250000];

        $this->actingAs($actor)->withHeaders($headers)->postJson('/api/invoices', $payload)->assertForbidden();
        $membership->update(['permissions' => ['finance.view_all' => true]]);
        $this->actingAs($actor)->withHeaders($headers)->postJson('/api/invoices', $payload)->assertForbidden();
        $membership->update(['permissions' => ['finance.manage' => true]]);
        $created = $this->actingAs($actor)->withHeaders($headers)->postJson('/api/invoices', $payload)->assertCreated()->assertJsonPath('invoice.title', 'Tuition');
        $this->assertDatabaseHas('invoices', ['id' => $created->json('invoice.id'), 'organization_id' => $organization->id, 'student_id' => $student->id, 'amount_rial' => 250000]);
        $this->actingAs($actor)->withHeaders($headers)->getJson('/api/invoices')->assertOk()->assertJsonCount(0, 'data');
    }
}
