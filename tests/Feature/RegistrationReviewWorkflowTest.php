<?php

namespace Tests\Feature;

use App\Models\Family;
use App\Models\FamilyGuardian;
use App\Models\Organization;
use App\Models\OrganizationMembership;
use App\Models\Student;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

class RegistrationReviewWorkflowTest extends TestCase
{
    use RefreshDatabase;

    private function user(string $name, string $status = 'active'): User
    {
        return User::create(['id' => (string) Str::ulid(), 'name' => $name, 'password' => 'test-password', 'status' => $status, 'password_change_required' => false]);
    }

    public function test_approval_activates_a_prelinked_student_account_and_creates_its_membership(): void
    {
        $org = Organization::create(['id' => (string) Str::ulid(), 'name' => 'Approval school', 'slug' => 'approve-'.Str::lower(Str::random(8)), 'type' => 'school', 'status' => 'active']);
        $admin = $this->user('Manager');
        $parent = $this->user('Parent', 'pending');
        $studentUser = $this->user('Imported student', 'pending');
        OrganizationMembership::create(['id' => (string) Str::ulid(), 'organization_id' => $org->id, 'user_id' => $admin->id, 'role_key' => 'school_manager', 'permissions' => [], 'status' => 'active']);
        $family = Family::create(['id' => (string) Str::ulid(), 'organization_id' => $org->id, 'created_by' => $parent->id, 'title' => 'Imported family', 'registration_status' => 'pending']);
        FamilyGuardian::create(['id' => (string) Str::ulid(), 'family_id' => $family->id, 'user_id' => $parent->id, 'name' => 'Parent', 'phone' => '09120000000', 'relationship' => 'mother', 'is_primary' => true, 'is_deceased' => false, 'can_pay' => true, 'can_view_financials' => true, 'verification_status' => 'otp_verified']);
        $student = Student::create(['id' => (string) Str::ulid(), 'organization_id' => $org->id, 'family_id' => $family->id, 'user_id' => $studentUser->id, 'student_number' => 'IMPORTED-1', 'first_name' => 'Imported', 'last_name' => 'Student', 'registration_status' => 'pending']);
        $headers = ['X-Organization-ID' => $org->id, 'X-Organization-Role' => 'school_manager'];
        $this->actingAs($admin)->withHeaders($headers)->postJson('/api/admin/registrations/'.$family->id.'/approve')->assertOk()->assertJsonPath('status', 'approved');
        $this->assertDatabaseHas('users', ['id' => $studentUser->id, 'status' => 'active']);
        $this->assertDatabaseHas('students', ['id' => $student->id, 'registration_status' => 'active']);
        $this->assertDatabaseHas('organization_memberships', ['organization_id' => $org->id, 'user_id' => $studentUser->id, 'role_key' => 'student', 'status' => 'active']);
        $this->assertSame([], OrganizationMembership::where('organization_id', $org->id)->where('user_id', $studentUser->id)->where('role_key', 'student')->firstOrFail()->permissions);
        $this->assertSame([], OrganizationMembership::where('organization_id', $org->id)->where('user_id', $parent->id)->where('role_key', 'guardian')->firstOrFail()->permissions);
    }

    public function test_registrations_approve_permission_grants_review_and_approval_not_other_admin_access(): void
    {
        $org = Organization::create(['id' => (string) Str::ulid(), 'name' => 'Delegated registration school', 'slug' => 'delegated-registration-'.Str::lower(Str::random(7)), 'type' => 'school', 'status' => 'active']);
        $reviewer = $this->user('Registration reviewer');
        $parent = $this->user('Pending parent', 'pending');
        $membership = OrganizationMembership::create(['id' => (string) Str::ulid(), 'organization_id' => $org->id, 'user_id' => $reviewer->id, 'role_key' => 'staff', 'permissions' => [], 'status' => 'active']);
        $family = Family::create(['id' => (string) Str::ulid(), 'organization_id' => $org->id, 'created_by' => $parent->id, 'title' => 'Pending family', 'registration_status' => 'pending']);
        FamilyGuardian::create(['id' => (string) Str::ulid(), 'family_id' => $family->id, 'user_id' => $parent->id, 'name' => 'Parent', 'phone' => '09120000000', 'relationship' => 'mother', 'is_primary' => true, 'is_deceased' => false, 'can_pay' => true, 'can_view_financials' => true, 'verification_status' => 'otp_verified']);
        $headers = ['X-Organization-ID' => $org->id, 'X-Organization-Role' => 'staff'];
        $this->actingAs($reviewer)->withHeaders($headers)->getJson('/api/admin/registrations')->assertForbidden();
        $this->actingAs($reviewer)->withHeaders($headers)->getJson('/api/admin/memberships')->assertForbidden();
        $membership->update(['permissions' => ['registrations.approve' => true]]);
        $this->actingAs($reviewer)->withHeaders($headers)->getJson('/api/admin/registrations')->assertOk()->assertJsonFragment(['id' => $family->id]);
        $this->actingAs($reviewer)->withHeaders($headers)->postJson('/api/admin/registrations/'.$family->id.'/approve')->assertOk()->assertJsonPath('status', 'approved');
        $this->assertDatabaseHas('families', ['id' => $family->id, 'registration_status' => 'approved']);
        $this->assertDatabaseHas('users', ['id' => $parent->id, 'status' => 'active']);
    }

    public function test_school_manager_cannot_approve_a_registration_owned_by_another_tenant(): void
    {
        $source = Organization::create(['id' => (string) Str::ulid(), 'name' => 'Registration source', 'slug' => 'registration-source-'.Str::lower(Str::random(7)), 'type' => 'school', 'status' => 'active']);
        $selected = Organization::create(['id' => (string) Str::ulid(), 'name' => 'Registration selected', 'slug' => 'registration-selected-'.Str::lower(Str::random(7)), 'type' => 'school', 'status' => 'active']);
        $manager = $this->user('Multi-tenant school manager');
        $parent = $this->user('Pending foreign parent', 'pending');
        foreach ([$source, $selected] as $organization) {
            OrganizationMembership::create(['id' => (string) Str::ulid(), 'organization_id' => $organization->id, 'user_id' => $manager->id, 'role_key' => 'school_manager', 'permissions' => [], 'status' => 'active']);
        }
        $family = Family::create(['id' => (string) Str::ulid(), 'organization_id' => $source->id, 'created_by' => $parent->id, 'title' => 'Foreign pending family', 'registration_status' => 'pending']);
        FamilyGuardian::create(['id' => (string) Str::ulid(), 'family_id' => $family->id, 'user_id' => $parent->id, 'name' => 'Pending parent', 'phone' => '09120000000', 'relationship' => 'mother', 'is_primary' => true, 'is_deceased' => false, 'verification_status' => 'otp_verified']);
        $headers = ['X-Organization-ID' => $selected->id, 'X-Organization-Role' => 'school_manager'];
        $this->actingAs($manager)->withHeaders($headers)->postJson('/api/admin/registrations/'.$family->id.'/approve')->assertNotFound();
        $this->assertDatabaseHas('families', ['id' => $family->id, 'organization_id' => $source->id, 'registration_status' => 'pending']);
        $this->assertDatabaseHas('users', ['id' => $parent->id, 'status' => 'pending']);
        $this->assertDatabaseMissing('organization_memberships', ['organization_id' => $selected->id, 'user_id' => $parent->id, 'role_key' => 'guardian']);
    }

    public function test_registration_review_does_not_expose_or_mutate_foreign_students_linked_by_family_id(): void
    {
        $org = Organization::create(['id' => (string) Str::ulid(), 'name' => 'Selected registration tenant', 'slug' => 'selected-reg-'.Str::lower(Str::random(8)), 'type' => 'school', 'status' => 'active']);
        $foreignOrg = Organization::create(['id' => (string) Str::ulid(), 'name' => 'Foreign registration tenant', 'slug' => 'foreign-reg-'.Str::lower(Str::random(8)), 'type' => 'school', 'status' => 'active']);
        $admin = $this->user('Review admin');
        $parent = $this->user('Pending parent', 'pending');
        $foreignUser = $this->user('Foreign student');
        OrganizationMembership::create(['id' => (string) Str::ulid(), 'organization_id' => $org->id, 'user_id' => $admin->id, 'role_key' => 'school_manager', 'permissions' => [], 'status' => 'active']);
        $family = Family::create(['id' => (string) Str::ulid(), 'organization_id' => $org->id, 'created_by' => $parent->id, 'title' => 'Selected family', 'registration_status' => 'pending']);
        FamilyGuardian::create(['id' => (string) Str::ulid(), 'family_id' => $family->id, 'user_id' => $parent->id, 'name' => 'Parent', 'relationship' => 'mother', 'is_primary' => true, 'is_deceased' => false, 'verification_status' => 'otp_verified']);
        $foreignStudent = Student::create(['id' => (string) Str::ulid(), 'organization_id' => $foreignOrg->id, 'family_id' => $family->id, 'user_id' => $foreignUser->id, 'student_number' => 'FOREIGN-REG-1', 'first_name' => 'Private', 'last_name' => 'Learner', 'health_profile' => ['notes' => 'must remain unchanged'], 'registration_status' => 'active']);
        $headers = ['X-Organization-ID' => $org->id, 'X-Organization-Role' => 'school_manager'];
        $this->actingAs($admin)->withHeaders($headers)->getJson('/api/admin/registrations')->assertOk()->assertJsonMissing(['student_number' => 'FOREIGN-REG-1'])->assertJsonMissing(['first_name' => 'Private']);
        $this->actingAs($admin)->withHeaders($headers)->postJson('/api/admin/registrations/'.$family->id.'/reject', ['reason' => 'مدارک پایه دانش‌آموز کامل نیست.'])->assertOk();
        $this->assertDatabaseHas('students', ['id' => $foreignStudent->id, 'organization_id' => $foreignOrg->id, 'registration_status' => 'active', 'first_name' => 'Private']);
        $this->assertSame('must remain unchanged', $foreignStudent->fresh()->health_profile['notes']);
        $this->assertDatabaseHas('families', ['id' => $family->id, 'organization_id' => $org->id, 'registration_status' => 'changes_requested']);
    }

    public function test_returning_for_correction_allows_verified_parent_to_reenter_and_resubmit(): void
    {
        $org = Organization::create(['id' => (string) Str::ulid(), 'name' => 'School', 'slug' => 'school-'.Str::lower(Str::random(8)), 'type' => 'school', 'status' => 'active']);
        $admin = $this->user('School manager');
        $parent = $this->user('Parent', 'pending');
        OrganizationMembership::create(['id' => (string) Str::ulid(), 'organization_id' => $org->id, 'user_id' => $admin->id, 'role_key' => 'school_manager', 'permissions' => [], 'status' => 'active']);
        $family = Family::create(['id' => (string) Str::ulid(), 'organization_id' => $org->id, 'created_by' => $parent->id, 'title' => 'Family', 'registration_status' => 'pending']);
        FamilyGuardian::create(['id' => (string) Str::ulid(), 'family_id' => $family->id, 'user_id' => $parent->id, 'name' => 'Parent', 'phone' => '09120000000', 'relationship' => 'mother', 'is_primary' => true, 'is_deceased' => false, 'can_pay' => true, 'can_view_financials' => true, 'verification_status' => 'otp_verified']);
        $this->actingAs($admin)->withHeaders(['X-Organization-ID' => $org->id, 'X-Organization-Role' => 'school_manager'])->postJson('/api/admin/registrations/'.$family->id.'/reject', ['reason' => 'مدارک پایه دانش‌آموز کامل نیست.'])->assertOk()->assertJsonPath('status', 'changes_requested');
        $this->assertDatabaseHas('families', ['id' => $family->id, 'registration_status' => 'changes_requested']);
        $this->assertDatabaseHas('users', ['id' => $parent->id, 'status' => 'active']);
        $this->assertDatabaseHas('organization_memberships', ['organization_id' => $org->id, 'user_id' => $parent->id, 'role_key' => 'guardian', 'status' => 'active']);
        $this->actingAs($parent->fresh())->withHeaders(['X-Organization-ID' => $org->id, 'X-Organization-Role' => 'guardian'])->getJson('/api/family/registration')->assertOk()->assertJsonPath('data.0.status', 'changes_requested');
    }
}
