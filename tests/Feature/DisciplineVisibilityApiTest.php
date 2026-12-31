<?php

namespace Tests\Feature;

use App\Models\BotConnection;
use App\Models\Classroom;
use App\Models\DisciplinaryRecord;
use App\Models\Family;
use App\Models\FamilyGuardian;
use App\Models\Organization;
use App\Models\OrganizationMembership;
use App\Models\Student;
use App\Models\StudentEnrollment;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

class DisciplineVisibilityApiTest extends TestCase
{
    use RefreshDatabase;

    private function user(string $name): User
    {
        return User::create(['id' => (string) Str::ulid(), 'name' => $name, 'password' => 'long-test-password', 'status' => 'active', 'password_change_required' => false]);
    }

    private function organization(string $name): Organization
    {
        return Organization::create(['id' => (string) Str::ulid(), 'name' => $name, 'slug' => Str::slug($name).'-'.Str::lower(Str::random(8)), 'type' => 'school', 'status' => 'active']);
    }

    private function membership(Organization $organization, User $user, string $role, array $permissions = []): void
    {
        OrganizationMembership::create(['id' => (string) Str::ulid(), 'organization_id' => $organization->id, 'user_id' => $user->id, 'role_key' => $role, 'permissions' => $permissions, 'status' => 'active']);
    }

    private function classroom(Organization $organization, string $name): Classroom
    {
        return Classroom::create(['id' => (string) Str::ulid(), 'organization_id' => $organization->id, 'academic_year' => '1405-1406', 'grade' => 'grade-7', 'field_of_study' => '', 'section_name' => $name, 'status' => 'active']);
    }

    private function student(Organization $organization, Classroom $classroom, string $number, ?string $familyId = null): Student
    {
        $student = Student::create(['id' => (string) Str::ulid(), 'organization_id' => $organization->id, 'family_id' => $familyId, 'student_number' => $number, 'first_name' => 'Student', 'last_name' => $number, 'grade' => 'grade-7', 'registration_status' => 'active']);
        StudentEnrollment::create(['id' => (string) Str::ulid(), 'organization_id' => $organization->id, 'student_id' => $student->id, 'classroom_id' => $classroom->id, 'academic_year' => '1405-1406', 'grade' => 'grade-7', 'class_name' => $classroom->section_name, 'status' => 'active', 'starts_on' => '2026-09-01']);

        return $student;
    }

    private function headers(Organization $organization, string $role): array
    {
        return ['X-Organization-ID' => $organization->id, 'X-Organization-Role' => $role];
    }

    private function visibilityPayload(array $overrides = []): array
    {
        $roles = ['teacher', 'staff', 'finance', 'guardian', 'student'];
        $allFields = ['student_identity', 'classroom', 'summary', 'details', 'action_taken', 'follow_up_on', 'created_at'];
        $fieldVisibility = [];
        $roleCategories = [];
        foreach ($roles as $role) {
            foreach ($allFields as $field) {
                $fieldVisibility[$role][$field] = true;
            }
            $roleCategories[$role] = ['*'];
        }

        return array_merge([
            'role_visibility' => ['teacher' => 'summary', 'staff' => 'full', 'finance' => 'none', 'guardian' => 'full', 'student' => 'none'],
            'field_visibility' => $fieldVisibility,
            'role_categories' => $roleCategories,
        ], $overrides);
    }

    public function test_role_visibility_redacts_fields_and_students_are_limited_to_their_family_and_class(): void
    {
        $organization = $this->organization('Discipline school');
        $manager = $this->user('Discipline manager');
        $teacher = $this->user('Assigned teacher');
        $guardian = $this->user('Student guardian');
        $otherGuardian = $this->user('Other guardian');
        $this->membership($organization, $manager, 'school_manager');
        $this->membership($organization, $teacher, 'teacher');
        $this->membership($organization, $guardian, 'guardian');
        $this->membership($organization, $otherGuardian, 'guardian');
        $classroom = $this->classroom($organization, '7A');
        $classroom->teachers()->attach($teacher->id);
        $family = Family::create(['id' => (string) Str::ulid(), 'organization_id' => $organization->id, 'created_by' => $manager->id, 'title' => 'Discipline family', 'registration_status' => 'approved']);
        FamilyGuardian::create(['id' => (string) Str::ulid(), 'family_id' => $family->id, 'user_id' => $guardian->id, 'name' => 'Guardian', 'relationship' => 'parent', 'is_primary' => true, 'is_deceased' => false, 'verification_status' => 'otp_verified']);
        BotConnection::create(['id' => (string) Str::ulid(), 'organization_id' => $organization->id, 'user_id' => $guardian->id, 'platform' => 'telegram', 'external_chat_id' => 'discipline-chat', 'status' => 'active', 'connected_at' => now()]);
        $otherFamily = Family::create(['id' => (string) Str::ulid(), 'organization_id' => $organization->id, 'created_by' => $manager->id, 'title' => 'Other discipline family', 'registration_status' => 'approved']);
        FamilyGuardian::create(['id' => (string) Str::ulid(), 'family_id' => $otherFamily->id, 'user_id' => $otherGuardian->id, 'name' => 'Other Guardian', 'relationship' => 'parent', 'is_primary' => true, 'is_deceased' => false, 'verification_status' => 'otp_verified']);
        BotConnection::create(['id' => (string) Str::ulid(), 'organization_id' => $organization->id, 'user_id' => $otherGuardian->id, 'platform' => 'telegram', 'external_chat_id' => 'other-discipline-chat', 'status' => 'active', 'connected_at' => now()]);
        $student = $this->student($organization, $classroom, 'DISC-1', $family->id);
        $otherStudent = $this->student($organization, $classroom, 'DISC-2');
        $managerHeaders = $this->headers($organization, 'school_manager');

        $this->actingAs($manager)->withHeaders($managerHeaders)->getJson('/api/admin/discipline/visibility')->assertOk()->assertJsonPath('configured', false)->assertJsonPath('role_visibility.guardian', 'none');
        $this->actingAs($manager)->withHeaders($managerHeaders)->putJson('/api/admin/discipline/visibility', $this->visibilityPayload())->assertOk()->assertJsonPath('role_visibility.teacher', 'summary');
        $created = $this->actingAs($manager)->withHeaders($managerHeaders)->postJson('/api/admin/discipline/records', [
            'student_id' => $student->id, 'classroom_id' => $classroom->id, 'incident_date' => '2026-11-14',
            'category' => 'رفتار کلاسی', 'summary' => 'گزارش کوتاه', 'details' => 'یادداشت محرمانهٔ مدیر',
            'action_taken' => 'گفت‌وگو با دانش‌آموز', 'status' => 'follow_up', 'follow_up_on' => '2026-11-20',
        ])->assertCreated()->assertJsonPath('record.details', 'یادداشت محرمانهٔ مدیر');
        $this->actingAs($manager)->withHeaders($managerHeaders)->postJson('/api/admin/discipline/records', [
            'student_id' => $otherStudent->id, 'classroom_id' => $classroom->id, 'incident_date' => '2026-11-15',
            'category' => 'پیگیری', 'summary' => 'رخداد دوم', 'details' => 'جزئیات دوم',
        ])->assertCreated();

        $teacherHeaders = $this->headers($organization, 'teacher');
        $teacherView = $this->actingAs($teacher)->withHeaders($teacherHeaders)->getJson('/api/discipline/records')->assertOk()->assertJsonCount(2, 'data')->assertJsonPath('data.0.visibility', 'summary');
        $this->assertArrayNotHasKey('summary', $teacherView->json('data.0'));
        $this->assertArrayNotHasKey('details', $teacherView->json('data.0'));
        $this->assertArrayNotHasKey('action_taken', $teacherView->json('data.0'));
        $this->assertArrayNotHasKey('student', $teacherView->json('data.0'));
        $this->assertArrayNotHasKey('classroom', $teacherView->json('data.0'));

        $guardianHeaders = $this->headers($organization, 'guardian');
        $guardianView = $this->actingAs($guardian)->withHeaders($guardianHeaders)->getJson('/api/discipline/records')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.visibility', 'full')->assertJsonPath('data.0.details', 'یادداشت محرمانهٔ مدیر');
        $this->assertSame($student->id, $guardianView->json('data.0.student.id'));
        $this->actingAs($otherGuardian)->withHeaders($guardianHeaders)->getJson('/api/discipline/records')->assertOk()->assertJsonCount(0, 'data');

        $appealResponse = $this->actingAs($guardian)->withHeaders($guardianHeaders)->postJson('/api/discipline/records/'.$created->json('record.id').'/appeals', ['reason' => 'درخواست بازبینی و توضیح بیشتر دربارهٔ این رخداد']);
        $appealResponse->assertCreated()->assertJsonPath('appeal.status', 'pending');
        $appealId = $appealResponse->json('appeal.id');
        $this->actingAs($guardian)->withHeaders($guardianHeaders)->postJson('/api/discipline/records/'.$created->json('record.id').'/appeals', ['reason' => 'درخواست تکراری برای همان رخداد'])->assertConflict();
        $this->actingAs($otherGuardian)->withHeaders($guardianHeaders)->postJson('/api/discipline/records/'.$created->json('record.id').'/appeals', ['reason' => 'درخواست سرپرست غیرمرتبط'])->assertNotFound();
        $this->actingAs($manager)->withHeaders($managerHeaders)->getJson('/api/admin/discipline/appeals')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $appealId);
        $this->actingAs($manager)->withHeaders($managerHeaders)->patchJson('/api/admin/discipline/appeals/'.$appealId, ['decision' => 'accepted', 'resolution' => 'درخواست پذیرفته شد و موضوع پیگیری می‌شود.'])->assertOk()->assertJsonPath('appeal.status', 'accepted');
        $this->actingAs($manager)->withHeaders($managerHeaders)->patchJson('/api/admin/discipline/appeals/'.$appealId, ['decision' => 'rejected', 'resolution' => 'تغییر دوباره مجاز نیست.'])->assertConflict();
        $this->actingAs($guardian)->withHeaders($guardianHeaders)->getJson('/api/discipline/my-appeals')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.status', 'accepted');

        $this->actingAs($manager)->withHeaders($managerHeaders)->patchJson('/api/admin/discipline/records/'.$created->json('record.id'), ['status' => 'closed', 'action_taken' => 'پیگیری تکمیل شد'])->assertOk()->assertJsonPath('record.status', 'closed');
        $this->assertDatabaseHas('audit_events', ['organization_id' => $organization->id, 'event_key' => 'discipline.records.viewed']);
        $this->assertDatabaseHas('audit_events', ['organization_id' => $organization->id, 'event_key' => 'discipline.record.updated']);
    }

    public function test_default_deny_write_permissions_and_tenant_boundaries_are_enforced(): void
    {
        $organization = $this->organization('Discipline tenant A');
        $foreignOrganization = $this->organization('Discipline tenant B');
        $manager = $this->user('Tenant manager');
        $staff = $this->user('Unprivileged staff');
        $this->membership($organization, $manager, 'school_manager');
        $this->membership($organization, $staff, 'staff');
        $classroom = $this->classroom($organization, '7A');
        $foreignClassroom = $this->classroom($foreignOrganization, 'Foreign');
        $student = $this->student($organization, $classroom, 'DISC-LOCAL');
        $foreignStudent = $this->student($foreignOrganization, $foreignClassroom, 'DISC-FOREIGN');
        $managerHeaders = $this->headers($organization, 'school_manager');
        $staffHeaders = $this->headers($organization, 'staff');

        $this->actingAs($staff)->withHeaders($staffHeaders)->getJson('/api/discipline/records')->assertForbidden();
        $this->actingAs($staff)->withHeaders($staffHeaders)->putJson('/api/admin/discipline/visibility', $this->visibilityPayload())->assertForbidden();
        $this->actingAs($manager)->withHeaders($managerHeaders)->putJson('/api/admin/discipline/visibility', $this->visibilityPayload(['role_visibility' => ['teacher' => 'invalid', 'staff' => 'full', 'finance' => 'none', 'guardian' => 'none', 'student' => 'none']]))->assertUnprocessable();
        $this->actingAs($manager)->withHeaders($managerHeaders)->postJson('/api/admin/discipline/records', [
            'student_id' => $foreignStudent->id, 'incident_date' => '2026-11-14', 'category' => 'x', 'summary' => 'x', 'details' => 'x',
        ])->assertNotFound();
        $this->actingAs($manager)->withHeaders($managerHeaders)->postJson('/api/admin/discipline/records', [
            'student_id' => $student->id, 'classroom_id' => $foreignClassroom->id, 'incident_date' => '2026-11-14', 'category' => 'x', 'summary' => 'x', 'details' => 'x',
        ])->assertNotFound();
        $this->actingAs($manager)->withHeaders($managerHeaders)->putJson('/api/admin/discipline/visibility', $this->visibilityPayload(['role_visibility' => ['teacher' => 'none', 'staff' => 'full', 'finance' => 'none', 'guardian' => 'none', 'student' => 'none']]))->assertOk();
        $this->assertDatabaseMissing('disciplinary_records', ['organization_id' => $organization->id]);
    }

    public function test_sensitive_discipline_csv_is_manager_only_tenant_scoped_audited_and_formula_safe(): void
    {
        $organization = $this->organization('Discipline export tenant');
        $foreignOrganization = $this->organization('Foreign discipline export tenant');
        $manager = $this->user('Discipline export manager');
        $teacher = $this->user('Discipline export teacher');
        $this->membership($organization, $manager, 'school_manager');
        $this->membership($organization, $teacher, 'teacher');
        $classroom = $this->classroom($organization, 'Export 7A');
        $student = $this->student($organization, $classroom, 'DISC-EXPORT');
        $foreignClassroom = $this->classroom($foreignOrganization, 'Foreign 7A');
        $foreignStudent = $this->student($foreignOrganization, $foreignClassroom, 'DISC-FOREIGN-EXPORT');
        $headers = $this->headers($organization, 'school_manager');

        $this->actingAs($manager)->withHeaders($headers)->postJson('/api/admin/discipline/records', [
            'student_id' => $student->id, 'classroom_id' => $classroom->id, 'incident_date' => '2026-11-14',
            'category' => 'پیگیری آموزشی', 'summary' => '=HYPERLINK("https://example.invalid","x")',
            'details' => 'متن محرمانهٔ CSV',
        ])->assertCreated();
        DisciplinaryRecord::create([
            'id' => (string) Str::ulid(), 'organization_id' => $foreignOrganization->id,
            'student_id' => $foreignStudent->id, 'classroom_id' => $foreignClassroom->id,
            'incident_date' => '2026-11-14', 'category' => 'FOREIGN-CATEGORY',
            'summary' => 'FOREIGN-DISCIPLINE-SECRET', 'details' => 'foreign details',
            'status' => 'open', 'created_by' => $manager->id,
        ]);

        $csv = $this->actingAs($manager)->withHeaders($headers)->get('/api/admin/discipline/records/export')->assertOk()
            ->assertHeader('Cache-Control', 'max-age=0, no-store, private')->assertHeader('X-Content-Type-Options', 'nosniff')->streamedContent();
        $this->assertStringStartsWith("\xEF\xBB\xBF", $csv);
        $this->assertStringContainsString("'=HYPERLINK", $csv);
        $this->assertStringContainsString('متن محرمانهٔ CSV', $csv);
        $this->assertStringNotContainsString('FOREIGN-DISCIPLINE-SECRET', $csv);
        $this->actingAs($teacher)->withHeaders($this->headers($organization, 'teacher'))->getJson('/api/admin/discipline/records/export')->assertForbidden();
        $this->assertDatabaseHas('audit_events', ['organization_id' => $organization->id, 'event_key' => 'discipline.records.exported']);
    }
}
