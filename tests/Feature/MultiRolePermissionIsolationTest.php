<?php

namespace Tests\Feature;

use App\Models\Invoice;
use App\Models\Organization;
use App\Models\OrganizationMembership;
use App\Models\Student;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

class MultiRolePermissionIsolationTest extends TestCase
{
    use RefreshDatabase;

    public function test_permissions_are_resolved_only_from_the_explicitly_selected_role_context(): void
    {
        $org = Organization::create(['id' => (string) Str::ulid(), 'name' => 'Multi-role school', 'slug' => 'multi-role-'.Str::lower(Str::random(7)), 'type' => 'school', 'status' => 'active']);
        $user = User::create(['id' => (string) Str::ulid(), 'name' => 'Two-role operator', 'password' => 'multi-role-test-password', 'status' => 'active', 'password_change_required' => false]);
        OrganizationMembership::create(['id' => (string) Str::ulid(), 'organization_id' => $org->id, 'user_id' => $user->id, 'role_key' => 'teacher', 'permissions' => ['courses.manage' => true], 'status' => 'active']);
        OrganizationMembership::create(['id' => (string) Str::ulid(), 'organization_id' => $org->id, 'user_id' => $user->id, 'role_key' => 'finance', 'permissions' => ['finance.view_all' => true], 'status' => 'active']);
        $student = Student::create(['id' => (string) Str::ulid(), 'organization_id' => $org->id, 'student_number' => 'MULTI-ROLE-1', 'first_name' => 'Learner', 'last_name' => 'One', 'registration_status' => 'active']);
        $invoice = Invoice::create(['id' => (string) Str::ulid(), 'organization_id' => $org->id, 'student_id' => $student->id, 'number' => 'MULTI-ROLE-INV-1', 'title' => 'Tuition', 'amount_rial' => 75000, 'paid_rial' => 0, 'status' => 'unpaid']);

        $teacherHeaders = ['X-Organization-ID' => $org->id, 'X-Organization-Role' => 'teacher'];
        $financeHeaders = ['X-Organization-ID' => $org->id, 'X-Organization-Role' => 'finance'];
        $this->actingAs($user)->withHeaders($teacherHeaders)->postJson('/api/courses', ['title' => 'Teacher-only course'])
            ->assertCreated()->assertJsonPath('course.title', 'Teacher-only course');
        $this->actingAs($user)->withHeaders($financeHeaders)->postJson('/api/courses', ['title' => 'Forbidden inherited course'])
            ->assertForbidden();
        $this->actingAs($user)->withHeaders($financeHeaders)->getJson('/api/invoices')->assertOk()->assertJsonPath('total', 1)->assertJsonPath('data.0.id', $invoice->id);
        $this->actingAs($user)->withHeaders($teacherHeaders)->getJson('/api/invoices')->assertOk()->assertJsonPath('total', 0);
    }
}
