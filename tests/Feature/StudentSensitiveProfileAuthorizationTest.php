<?php

namespace Tests\Feature;

use App\Models\Classroom;
use App\Models\Family;
use App\Models\FamilyGuardian;
use App\Models\Organization;
use App\Models\OrganizationMembership;
use App\Models\Student;
use App\Models\StudentEnrollment;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

class StudentSensitiveProfileAuthorizationTest extends TestCase
{
    use RefreshDatabase;

    public function test_teacher_requires_explicit_sensitive_profile_permissions(): void
    {
        $org = Organization::create(['id' => (string) Str::ulid(), 'name' => 'Sensitive school', 'slug' => 'sensitive-'.Str::lower(Str::random(7)), 'type' => 'school', 'status' => 'active']);
        $teacher = User::create(['id' => (string) Str::ulid(), 'name' => 'Teacher', 'password' => 'long-test-password', 'status' => 'active', 'password_change_required' => false]);
        $membership = OrganizationMembership::create(['id' => (string) Str::ulid(), 'organization_id' => $org->id, 'user_id' => $teacher->id, 'role_key' => 'teacher', 'permissions' => [], 'status' => 'active']);
        $student = Student::create(['id' => (string) Str::ulid(), 'organization_id' => $org->id, 'student_number' => 'SEC-1', 'first_name' => 'Learner', 'last_name' => 'One', 'registration_status' => 'active', 'health_profile' => ['notes' => 'private']]);
        $headers = ['X-Organization-ID' => $org->id, 'X-Organization-Role' => 'teacher'];
        $this->actingAs($teacher)->withHeaders($headers)->getJson('/api/admin/students/'.$student->id.'/sensitive-profile')->assertForbidden();
        $this->actingAs($teacher)->withHeaders($headers)->putJson('/api/admin/students/'.$student->id.'/sensitive-profile', ['health_profile' => ['notes' => 'updated']])->assertForbidden();
        $membership->update(['permissions' => ['student.sensitive.read' => true]]);
        $this->actingAs($teacher)->withHeaders($headers)->getJson('/api/admin/students/'.$student->id.'/sensitive-profile')->assertOk()->assertJsonPath('health_profile.notes', 'private');
        $this->actingAs($teacher)->withHeaders($headers)->putJson('/api/admin/students/'.$student->id.'/sensitive-profile', ['health_profile' => ['notes' => 'updated']])->assertForbidden();
        $membership->update(['permissions' => ['student.sensitive.read' => true, 'student.sensitive.review' => true]]);
        $this->actingAs($teacher)->withHeaders($headers)->putJson('/api/admin/students/'.$student->id.'/sensitive-profile', ['health_profile' => ['notes' => 'reviewed']])->assertOk();
        $this->assertSame('reviewed', $student->fresh()->health_profile['notes']);
        $this->assertSame('school_review', $student->fresh()->health_profile['source']);
    }

    public function test_sensitive_dossier_read_and_review_are_tenant_scoped_for_multiorganization_staff(): void
    {
        $source = Organization::create(['id' => (string) Str::ulid(), 'name' => 'Sensitive source tenant', 'slug' => 'sensitive-source-'.Str::lower(Str::random(7)), 'type' => 'school', 'status' => 'active']);
        $selected = Organization::create(['id' => (string) Str::ulid(), 'name' => 'Sensitive selected tenant', 'slug' => 'sensitive-selected-'.Str::lower(Str::random(7)), 'type' => 'school', 'status' => 'active']);
        $reviewer = User::create(['id' => (string) Str::ulid(), 'name' => 'Cross-tenant reviewer', 'password' => 'long-test-password', 'status' => 'active', 'password_change_required' => false]);
        foreach ([$source, $selected] as $organization) {
            OrganizationMembership::create(['id' => (string) Str::ulid(), 'organization_id' => $organization->id, 'user_id' => $reviewer->id, 'role_key' => 'teacher', 'permissions' => ['student.sensitive.read' => true, 'student.sensitive.review' => true], 'status' => 'active']);
        }
        $student = Student::create(['id' => (string) Str::ulid(), 'organization_id' => $source->id, 'student_number' => 'CROSS-SENSITIVE-1', 'first_name' => 'Private', 'last_name' => 'Learner', 'registration_status' => 'active', 'health_profile' => ['notes' => 'cross-tenant-health-secret']]);
        $headers = ['X-Organization-ID' => $selected->id, 'X-Organization-Role' => 'teacher'];
        $this->actingAs($reviewer)->withHeaders($headers)->getJson('/api/admin/students/'.$student->id.'/sensitive-profile')->assertNotFound();
        $this->actingAs($reviewer)->withHeaders($headers)->putJson('/api/admin/students/'.$student->id.'/sensitive-profile', ['health_profile' => ['notes' => 'cross-tenant-write']])->assertNotFound();
        $this->assertSame('cross-tenant-health-secret', $student->fresh()->health_profile['notes']);
        $this->assertDatabaseMissing('audit_events', ['organization_id' => $selected->id, 'event_key' => 'student.sensitive_profile.viewed']);
        $this->assertDatabaseMissing('audit_events', ['organization_id' => $selected->id, 'event_key' => 'student.sensitive_profile.reviewed']);
    }

    public function test_sensitive_profile_schema_rejects_spoofed_review_metadata_and_returns_no_store(): void
    {
        $org = Organization::create(['id' => (string) Str::ulid(), 'name' => 'Sensitive schema', 'slug' => 'sensitive-schema-'.Str::lower(Str::random(7)), 'type' => 'school', 'status' => 'active']);
        $teacher = User::create(['id' => (string) Str::ulid(), 'name' => 'Reviewer', 'password' => 'long-test-password', 'status' => 'active', 'password_change_required' => false]);
        OrganizationMembership::create(['id' => (string) Str::ulid(), 'organization_id' => $org->id, 'user_id' => $teacher->id, 'role_key' => 'teacher', 'permissions' => ['student.sensitive.read' => true, 'student.sensitive.review' => true], 'status' => 'active']);
        $student = Student::create(['id' => (string) Str::ulid(), 'organization_id' => $org->id, 'student_number' => 'SEC-2', 'first_name' => 'Learner', 'last_name' => 'Two', 'registration_status' => 'active', 'health_profile' => ['notes' => 'existing', 'conditions' => [['name' => 'Old condition 1'], ['name' => 'Old condition 2']]]]);
        $headers = ['X-Organization-ID' => $org->id, 'X-Organization-Role' => 'teacher'];
        $this->actingAs($teacher)->withHeaders($headers)->putJson('/api/admin/students/'.$student->id.'/sensitive-profile', ['health_profile' => ['notes' => 'attempted', 'reviewed_by' => 'attacker-id', 'source' => 'parent_verified']])->assertUnprocessable();
        $this->assertSame('existing', $student->fresh()->health_profile['notes']);
        $this->actingAs($teacher)->withHeaders($headers)->putJson('/api/admin/students/'.$student->id.'/sensitive-profile', ['health_profile' => ['conditions' => [['name' => 'Asthma', 'severity' => 'medium', 'notes' => 'Seasonal']], 'notes' => 'Reviewed note'], 'insurance_profile' => ['basic' => ['status' => 'insured', 'provider' => 'Example insurer', 'valid_from' => '2026-01-01', 'valid_until' => '2026-12-31']], 'support_profile' => ['agency' => 'School counselor', 'status' => 'active', 'notes' => 'Weekly check-in']])->assertOk();
        $this->assertSame('school_review', $student->fresh()->health_profile['source']);
        $this->assertCount(1, $student->fresh()->health_profile['conditions']);
        $profile = $this->actingAs($teacher)->withHeaders($headers)->getJson('/api/admin/students/'.$student->id.'/sensitive-profile')->assertOk()->assertHeader('Cache-Control', 'max-age=0, no-store, private');
        $this->assertSame($teacher->id, $profile->json('health_profile.reviewed_by'));
        $this->assertDatabaseHas('audit_events', ['organization_id' => $org->id, 'event_key' => 'student.sensitive_profile.reviewed']);
        $this->assertDatabaseHas('audit_events', ['organization_id' => $org->id, 'event_key' => 'student.sensitive_profile.viewed']);
    }

    public function test_student_profiles_do_not_serialize_foreign_guardians_or_classroom_enrollments(): void
    {
        $selected = Organization::create(['id' => (string) Str::ulid(), 'name' => 'Student profile tenant', 'slug' => 'student-profile-'.Str::lower(Str::random(7)), 'type' => 'school', 'status' => 'active']);
        $foreign = Organization::create(['id' => (string) Str::ulid(), 'name' => 'Foreign profile tenant', 'slug' => 'foreign-profile-'.Str::lower(Str::random(7)), 'type' => 'school', 'status' => 'active']);
        $manager = User::create(['id' => (string) Str::ulid(), 'name' => 'Profile manager', 'password' => 'long-test-password', 'status' => 'active', 'password_change_required' => false]);
        $parent = User::create(['id' => (string) Str::ulid(), 'name' => 'Foreign parent', 'password' => 'long-test-password', 'status' => 'active', 'password_change_required' => false]);
        $learner = User::create(['id' => (string) Str::ulid(), 'name' => 'Selected learner', 'password' => 'long-test-password', 'status' => 'active', 'password_change_required' => false]);
        OrganizationMembership::create(['id' => (string) Str::ulid(), 'organization_id' => $selected->id, 'user_id' => $manager->id, 'role_key' => 'school_manager', 'permissions' => [], 'status' => 'active']);
        $family = Family::create(['id' => (string) Str::ulid(), 'organization_id' => $foreign->id, 'created_by' => $parent->id, 'title' => 'Foreign family', 'registration_status' => 'approved']);
        FamilyGuardian::create(['id' => (string) Str::ulid(), 'family_id' => $family->id, 'user_id' => $parent->id, 'name' => 'Secret foreign guardian', 'relationship' => 'mother', 'is_primary' => true, 'is_deceased' => false, 'can_view_financials' => true]);
        $student = Student::create(['id' => (string) Str::ulid(), 'organization_id' => $selected->id, 'family_id' => $family->id, 'user_id' => $learner->id, 'student_number' => 'SELECTED-STUDENT', 'first_name' => 'Selected', 'last_name' => 'Learner', 'grade' => 'grade-8', 'registration_status' => 'active']);
        $foreignClassroom = Classroom::create(['id' => (string) Str::ulid(), 'organization_id' => $foreign->id, 'academic_year' => '1405-1406', 'grade' => 'grade-8', 'field_of_study' => 'science', 'section_name' => 'Foreign section', 'status' => 'active']);
        StudentEnrollment::create(['id' => (string) Str::ulid(), 'organization_id' => $selected->id, 'student_id' => $student->id, 'classroom_id' => $foreignClassroom->id, 'academic_year' => '1405-1406', 'grade' => 'grade-8', 'class_name' => 'Foreign section', 'status' => 'active', 'starts_on' => today()]);
        $headers = ['X-Organization-ID' => $selected->id, 'X-Organization-Role' => 'school_manager'];
        $this->actingAs($manager)->withHeaders($headers)->getJson('/api/admin/students/'.$student->id.'/sensitive-profile')->assertOk()->assertJsonPath('guardian_flags', null)->assertJsonMissing(['name' => 'Secret foreign guardian']);
        $this->actingAs($manager)->withHeaders($headers)->getJson('/api/students/'.$student->id)->assertOk()->assertJsonPath('enrollments', [])->assertJsonMissing(['class_name' => 'Foreign section'])->assertJsonMissing(['classroom_id' => $foreignClassroom->id]);
        $this->actingAs($manager)->withHeaders($headers)->getJson('/api/students')->assertOk()->assertJsonMissing(['class_name' => 'Foreign section'])->assertJsonMissing(['classroom_id' => $foreignClassroom->id]);
    }

    public function test_sensitive_fields_are_encrypted_at_rest_and_absent_from_standard_student_payloads(): void
    {
        $org = Organization::create(['id' => (string) Str::ulid(), 'name' => 'Sensitive storage', 'slug' => 'sensitive-storage-'.Str::lower(Str::random(7)), 'type' => 'school', 'status' => 'active']);
        $manager = User::create(['id' => (string) Str::ulid(), 'name' => 'Records manager', 'password' => 'long-test-password', 'status' => 'active', 'password_change_required' => false]);
        OrganizationMembership::create(['id' => (string) Str::ulid(), 'organization_id' => $org->id, 'user_id' => $manager->id, 'role_key' => 'school_manager', 'permissions' => [], 'status' => 'active']);
        $student = Student::create(['id' => (string) Str::ulid(), 'organization_id' => $org->id, 'student_number' => 'ENCRYPTED-1', 'first_name' => 'Sensitive', 'last_name' => 'Record', 'registration_status' => 'active', 'health_profile' => ['notes' => 'secret-health-note-83f1'], 'insurance_profile' => ['basic' => ['provider' => 'secret-insurer-42ac']], 'support_profile' => ['agency' => 'secret-support-agency-91d0']]);
        foreach (['health_profile' => 'secret-health-note-83f1', 'insurance_profile' => 'secret-insurer-42ac', 'support_profile' => 'secret-support-agency-91d0'] as $column => $secret) {
            $stored = (string) DB::table('students')->where('id', $student->id)->value($column);
            $this->assertNotSame('', $stored);
            $this->assertStringNotContainsString($secret, $stored);
        }
        $response = $this->actingAs($manager)->withHeaders(['X-Organization-ID' => $org->id, 'X-Organization-Role' => 'school_manager'])->getJson('/api/students/'.$student->id)->assertOk();
        $this->assertStringNotContainsString('secret-health-note-83f1', $response->getContent());
        $this->assertStringNotContainsString('secret-insurer-42ac', $response->getContent());
        $this->assertStringNotContainsString('secret-support-agency-91d0', $response->getContent());
        $this->assertArrayNotHasKey('health_profile', $response->json('student'));
        $this->assertArrayNotHasKey('insurance_profile', $response->json('student'));
        $this->assertArrayNotHasKey('support_profile', $response->json('student'));
    }
}
