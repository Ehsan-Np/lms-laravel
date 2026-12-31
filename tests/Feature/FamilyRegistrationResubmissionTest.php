<?php

namespace Tests\Feature;

use App\Models\Family;
use App\Models\FamilyDocument;
use App\Models\FamilyGuardian;
use App\Models\Organization;
use App\Models\OrganizationMembership;
use App\Models\Student;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

class FamilyRegistrationResubmissionTest extends TestCase
{
    use RefreshDatabase;

    private function user(string $name): User
    {
        return User::create(['id' => (string) Str::ulid(), 'name' => $name, 'password' => 'test-password', 'status' => 'active', 'password_change_required' => false]);
    }

    private function organization(): Organization
    {
        return Organization::create(['id' => (string) Str::ulid(), 'name' => 'School', 'slug' => 'school-'.Str::lower(Str::random(8)), 'type' => 'school', 'status' => 'active']);
    }

    public function test_verified_parent_can_correct_and_resubmit_a_returned_family_application(): void
    {
        $org = $this->organization();
        $parent = $this->user('Parent');
        OrganizationMembership::create(['id' => (string) Str::ulid(), 'organization_id' => $org->id, 'user_id' => $parent->id, 'role_key' => 'guardian', 'permissions' => [], 'status' => 'active']);
        $family = Family::create(['id' => (string) Str::ulid(), 'organization_id' => $org->id, 'created_by' => $parent->id, 'title' => 'Old title', 'registration_status' => 'changes_requested', 'rejection_reason' => 'درج پایه لازم است']);
        FamilyGuardian::create(['id' => (string) Str::ulid(), 'family_id' => $family->id, 'user_id' => $parent->id, 'name' => 'Parent', 'relationship' => 'mother', 'is_primary' => true, 'is_deceased' => false, 'can_pay' => true, 'can_view_financials' => true, 'verification_status' => 'otp_verified']);
        $student = Student::create(['id' => (string) Str::ulid(), 'organization_id' => $org->id, 'family_id' => $family->id, 'student_number' => 'ST-1', 'first_name' => 'Old', 'last_name' => 'Name', 'grade' => null, 'registration_status' => 'pending']);
        $body = ['parent' => ['name' => 'Parent Updated', 'relationship' => 'mother'], 'second_parent' => ['name' => 'Second Parent', 'national_id' => '1234567890', 'phone' => '09121111111', 'relationship' => 'father', 'is_deceased' => false], 'students' => [['id' => $student->id, 'first_name' => 'New', 'last_name' => 'Name', 'student_number' => 'ST-1', 'grade' => 'grade-8', 'health_profile' => ['conditions' => [], 'notes' => ''], 'insurance_profile' => ['basic' => ['status' => 'unknown']], 'support_profile' => []]]];
        $this->actingAs($parent)->withHeaders(['X-Organization-ID' => $org->id, 'X-Organization-Role' => 'guardian'])->putJson('/api/family/registration/'.$family->id, $body)->assertOk()->assertJsonPath('status', 'pending_school_review');
        $this->assertDatabaseHas('families', ['id' => $family->id, 'registration_status' => 'pending', 'rejection_reason' => null]);
        $this->assertDatabaseHas('students', ['id' => $student->id, 'first_name' => 'New', 'grade' => 'grade-8', 'registration_status' => 'pending']);
        $this->assertDatabaseHas('family_guardians', ['family_id' => $family->id, 'name' => 'Second Parent', 'is_primary' => false]);
        $this->actingAs($parent)->withHeaders(['X-Organization-ID' => $org->id, 'X-Organization-Role' => 'guardian'])->getJson('/api/family/registration')->assertOk()->assertJsonPath('data.0.status', 'pending');
    }

    public function test_resubmission_and_parent_registration_view_exclude_foreign_students_and_documents_linked_to_family_id(): void
    {
        $org = $this->organization();
        $foreignOrg = $this->organization();
        $parent = $this->user('Parent');
        $foreignUser = $this->user('Foreign student');
        OrganizationMembership::create(['id' => (string) Str::ulid(), 'organization_id' => $org->id, 'user_id' => $parent->id, 'role_key' => 'guardian', 'permissions' => [], 'status' => 'active']);
        $family = Family::create(['id' => (string) Str::ulid(), 'organization_id' => $org->id, 'created_by' => $parent->id, 'title' => 'Returned family', 'registration_status' => 'changes_requested']);
        FamilyGuardian::create(['id' => (string) Str::ulid(), 'family_id' => $family->id, 'user_id' => $parent->id, 'name' => 'Parent', 'relationship' => 'mother', 'is_primary' => true, 'is_deceased' => false, 'can_pay' => true, 'can_view_financials' => true, 'verification_status' => 'otp_verified']);
        $foreignStudent = Student::create(['id' => (string) Str::ulid(), 'organization_id' => $foreignOrg->id, 'family_id' => $family->id, 'student_number' => 'FOREIGN-RESUBMIT', 'first_name' => 'Private', 'last_name' => 'Student', 'health_profile' => ['notes' => 'foreign health record'], 'registration_status' => 'pending']);
        FamilyDocument::create(['id' => (string) Str::ulid(), 'organization_id' => $foreignOrg->id, 'family_id' => $family->id, 'student_id' => $foreignStudent->id, 'uploaded_by' => $foreignUser->id, 'document_type' => 'other', 'disk_path' => 'foreign-family/'.Str::ulid().'.pdf', 'original_name' => 'foreign.pdf', 'mime_type' => 'application/pdf', 'size_bytes' => 128, 'review_status' => 'pending']);
        $headers = ['X-Organization-ID' => $org->id, 'X-Organization-Role' => 'guardian'];
        $this->actingAs($parent)->withHeaders($headers)->getJson('/api/family/registration')->assertOk()->assertJsonPath('data.0.students', [])->assertJsonPath('data.0.documents', [])->assertJsonMissing(['student_number' => 'FOREIGN-RESUBMIT'])->assertJsonMissing(['original_name' => 'foreign.pdf']);
        $payload = ['parent' => ['name' => 'Parent Updated', 'relationship' => 'mother'], 'second_parent' => ['name' => 'Second Parent', 'national_id' => '1112223334', 'phone' => '09121111111', 'relationship' => 'father', 'is_deceased' => false], 'students' => [['id' => $foreignStudent->id, 'first_name' => 'Tampered', 'last_name' => 'Student', 'student_number' => 'FOREIGN-RESUBMIT', 'grade' => 'grade-8']]];
        $this->actingAs($parent)->withHeaders($headers)->putJson('/api/family/registration/'.$family->id, $payload)->assertUnprocessable();
        $this->assertDatabaseHas('students', ['id' => $foreignStudent->id, 'organization_id' => $foreignOrg->id, 'first_name' => 'Private', 'student_number' => 'FOREIGN-RESUBMIT']);
        $this->assertSame('foreign health record', $foreignStudent->fresh()->health_profile['notes']);
        $this->assertDatabaseHas('families', ['id' => $family->id, 'registration_status' => 'changes_requested', 'title' => 'Returned family']);
    }

    public function test_another_guardian_cannot_resubmit_someone_elses_family(): void
    {
        $org = $this->organization();
        $owner = $this->user('Owner');
        $other = $this->user('Other');
        foreach ([$owner, $other] as $user) {
            OrganizationMembership::create(['id' => (string) Str::ulid(), 'organization_id' => $org->id, 'user_id' => $user->id, 'role_key' => 'guardian', 'permissions' => [], 'status' => 'active']);
        }
        $family = Family::create(['id' => (string) Str::ulid(), 'organization_id' => $org->id, 'created_by' => $owner->id, 'title' => 'Private', 'registration_status' => 'changes_requested']);
        $this->actingAs($other)->withHeaders(['X-Organization-ID' => $org->id, 'X-Organization-Role' => 'guardian'])->putJson('/api/family/registration/'.$family->id, ['parent' => ['name' => 'x', 'relationship' => 'mother']])->assertNotFound();
    }
}
