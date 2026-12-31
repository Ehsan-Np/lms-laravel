<?php

namespace Tests\Feature;

use App\Models\BotConnection;
use App\Models\Course;
use App\Models\CourseEnrollment;
use App\Models\CourseLesson;
use App\Models\Exam;
use App\Models\ExamAttempt;
use App\Models\Family;
use App\Models\FamilyDocument;
use App\Models\FamilyGuardian;
use App\Models\Invoice;
use App\Models\LessonProgress;
use App\Models\Organization;
use App\Models\OrganizationMembership;
use App\Models\Student;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

class ReportAuthorizationTest extends TestCase
{
    use RefreshDatabase;

    private function user(string $name): User
    {
        return User::create(['id' => (string) Str::ulid(), 'name' => $name, 'password' => 'long-test-password', 'status' => 'active', 'password_change_required' => false]);
    }

    private function org(string $name): Organization
    {
        return Organization::create(['id' => (string) Str::ulid(), 'name' => $name, 'slug' => Str::slug($name).'-'.Str::lower(Str::random(7)), 'type' => 'school', 'status' => 'active']);
    }

    private function member(Organization $org, User $user, string $role, array $permissions = []): void
    {
        OrganizationMembership::create(['id' => (string) Str::ulid(), 'organization_id' => $org->id, 'user_id' => $user->id, 'role_key' => $role, 'permissions' => $permissions, 'status' => 'active']);
    }

    private function student(Organization $org, User $user, string $number, string $name): Student
    {
        return Student::create(['id' => (string) Str::ulid(), 'organization_id' => $org->id, 'user_id' => $user->id, 'student_number' => $number, 'first_name' => $name, 'last_name' => 'Learner', 'grade' => 'grade-7', 'registration_status' => 'active']);
    }

    public function test_report_catalog_and_registration_data_are_role_gated_and_tenant_scoped(): void
    {
        $org = $this->org('Report school');
        $other = $this->org('Other report school');
        $manager = $this->user('Manager');
        $teacher = $this->user('Teacher');
        $this->member($org, $manager, 'school_manager');
        $this->member($org, $teacher, 'teacher');
        Family::create(['id' => (string) Str::ulid(), 'organization_id' => $org->id, 'created_by' => $manager->id, 'title' => 'Current family', 'registration_status' => 'pending']);
        Family::create(['id' => (string) Str::ulid(), 'organization_id' => $other->id, 'created_by' => $manager->id, 'title' => 'Foreign family', 'registration_status' => 'pending']);
        $managerHeaders = ['X-Organization-ID' => $org->id, 'X-Organization-Role' => 'school_manager'];
        $teacherHeaders = ['X-Organization-ID' => $org->id, 'X-Organization-Role' => 'teacher'];
        $this->actingAs($manager)->withHeaders($managerHeaders)->getJson('/api/reports')->assertOk()->assertJsonFragment(['id' => 'registrations'])->assertJsonFragment(['id' => 'finance']);
        $this->actingAs($teacher)->withHeaders($teacherHeaders)->getJson('/api/reports')->assertOk()->assertJsonMissing(['id' => 'registrations'])->assertJsonMissing(['id' => 'finance']);
        $this->actingAs($teacher)->withHeaders($teacherHeaders)->getJson('/api/reports/registrations')->assertForbidden();
        $this->actingAs($manager)->withHeaders($managerHeaders)->getJson('/api/reports/registrations')->assertOk()->assertJsonPath('summary.total', 1)->assertJsonMissing(['family' => 'Foreign family']);
    }

    public function test_student_only_sees_own_student_and_invoice_report_records(): void
    {
        $org = $this->org('Learner report school');
        $ownUser = $this->user('Learner');
        $otherUser = $this->user('Other learner');
        $this->member($org, $ownUser, 'student');
        $this->member($org, $otherUser, 'student');
        $own = $this->student($org, $ownUser, 'OWN-1', 'Own');
        $other = $this->student($org, $otherUser, 'OTHER-1', 'Other');
        foreach ([[$own, 'OWN'], [$other, 'OTHER']] as [$student,$prefix]) {
            Invoice::create(['id' => (string) Str::ulid(), 'organization_id' => $org->id, 'student_id' => $student->id, 'number' => $prefix.'-INV', 'title' => 'Tuition', 'amount_rial' => 100000, 'paid_rial' => 0, 'status' => 'unpaid']);
        }
        $headers = ['X-Organization-ID' => $org->id, 'X-Organization-Role' => 'student'];
        $this->actingAs($ownUser);
        $this->withHeaders($headers)->getJson('/api/reports/students')->assertOk()->assertJsonPath('summary.visible_students', 1)->assertJsonFragment(['student_number' => 'OWN-1'])->assertJsonMissing(['student_number' => 'OTHER-1']);
        $this->withHeaders($headers)->getJson('/api/reports/finance')->assertOk()->assertJsonPath('summary.invoices', 1)->assertJsonFragment(['number' => 'OWN-INV'])->assertJsonMissing(['number' => 'OTHER-INV']);
    }

    public function test_guardian_finance_report_respects_can_view_financials_not_only_family_membership(): void
    {
        $org = $this->org('Finance privacy school');
        $guardian = $this->user('Guardian');
        $this->member($org, $guardian, 'guardian');
        $family = Family::create(['id' => (string) Str::ulid(), 'organization_id' => $org->id, 'created_by' => $guardian->id, 'title' => 'Guardian family', 'registration_status' => 'approved']);
        FamilyGuardian::create(['id' => (string) Str::ulid(), 'family_id' => $family->id, 'user_id' => $guardian->id, 'name' => 'Guardian', 'relationship' => 'mother', 'is_primary' => true, 'is_deceased' => false, 'can_pay' => true, 'can_view_financials' => false]);
        $student = Student::create(['id' => (string) Str::ulid(), 'organization_id' => $org->id, 'family_id' => $family->id, 'student_number' => 'PRIVATE-FIN-1', 'first_name' => 'Private', 'last_name' => 'Learner', 'grade' => 'grade-7', 'registration_status' => 'active']);
        Invoice::create(['id' => (string) Str::ulid(), 'organization_id' => $org->id, 'student_id' => $student->id, 'number' => 'PRIVATE-INV', 'title' => 'Tuition', 'amount_rial' => 50000, 'paid_rial' => 0, 'status' => 'unpaid']);
        BotConnection::create(['id' => (string) Str::ulid(), 'organization_id' => $org->id, 'user_id' => $guardian->id, 'platform' => 'telegram', 'external_chat_id' => 'finance-guardian-chat', 'status' => 'active', 'connected_at' => now()]);
        $headers = ['X-Organization-ID' => $org->id, 'X-Organization-Role' => 'guardian'];
        $this->actingAs($guardian)->withHeaders($headers)->getJson('/api/reports/finance')->assertOk()->assertJsonPath('summary.invoices', 0)->assertJsonMissing(['number' => 'PRIVATE-INV']);
        $this->actingAs($guardian)->withHeaders($headers)->getJson('/api/reports/options?resource=finance_students')->assertOk()->assertJsonPath('total', 0);
    }

    public function test_report_queries_keep_a_multitenant_manager_inside_the_selected_organization(): void
    {
        $source = $this->org('Report source tenant');
        $selected = $this->org('Report selected tenant');
        $manager = $this->user('Multi-tenant report manager');
        $this->member($source, $manager, 'school_manager');
        $this->member($selected, $manager, 'school_manager');
        $sourceStudentUser = $this->user('Source learner');
        $selectedStudentUser = $this->user('Selected learner');
        $sourceStudent = $this->student($source, $sourceStudentUser, 'SRC-REPORT-1', 'Source');
        $selectedStudent = $this->student($selected, $selectedStudentUser, 'SEL-REPORT-1', 'Selected');
        Invoice::create(['id' => (string) Str::ulid(), 'organization_id' => $source->id, 'student_id' => $sourceStudent->id, 'number' => 'SRC-REPORT-INV', 'title' => 'Source tuition', 'amount_rial' => 100000, 'paid_rial' => 0, 'status' => 'unpaid']);
        Invoice::create(['id' => (string) Str::ulid(), 'organization_id' => $selected->id, 'student_id' => $selectedStudent->id, 'number' => 'SEL-REPORT-INV', 'title' => 'Selected tuition', 'amount_rial' => 120000, 'paid_rial' => 0, 'status' => 'unpaid']);
        $headers = ['X-Organization-ID' => $selected->id, 'X-Organization-Role' => 'school_manager'];
        $this->actingAs($manager)->withHeaders($headers)->getJson('/api/reports/students')->assertOk()->assertJsonFragment(['student_number' => 'SEL-REPORT-1'])->assertJsonMissing(['student_number' => 'SRC-REPORT-1']);
        $this->actingAs($manager)->withHeaders($headers)->getJson('/api/reports/finance')->assertOk()->assertJsonFragment(['number' => 'SEL-REPORT-INV'])->assertJsonMissing(['number' => 'SRC-REPORT-INV']);
    }

    public function test_learning_report_excludes_course_enrollments_and_progress_for_foreign_tenant_students(): void
    {
        $source = $this->org('Foreign learning source');
        $selected = $this->org('Learning report tenant');
        $manager = $this->user('Learning report manager');
        $this->member($selected, $manager, 'school_manager');
        $foreignUser = $this->user('Foreign learner');
        $foreignStudent = $this->student($source, $foreignUser, 'FOREIGN-LEARN-1', 'Foreign');
        $selectedFamily = Family::create(['id' => (string) Str::ulid(), 'organization_id' => $selected->id, 'created_by' => $manager->id, 'title' => 'Selected family', 'registration_status' => 'approved']);
        $foreignStudent->update(['family_id' => $selectedFamily->id]);
        FamilyDocument::create(['id' => (string) Str::ulid(), 'organization_id' => $source->id, 'family_id' => $selectedFamily->id, 'student_id' => $foreignStudent->id, 'uploaded_by' => $foreignUser->id, 'document_type' => 'other', 'disk_path' => 'foreign-report-documents/'.Str::ulid().'.pdf', 'original_name' => 'foreign.pdf', 'mime_type' => 'application/pdf', 'size_bytes' => 128, 'review_status' => 'pending']);
        $course = Course::create(['id' => (string) Str::ulid(), 'organization_id' => $selected->id, 'created_by' => $manager->id, 'title' => 'Tenant course', 'subject' => 'Science', 'audience' => [], 'status' => 'published', 'published_at' => now()]);
        $lesson = CourseLesson::create(['id' => (string) Str::ulid(), 'course_id' => $course->id, 'title' => 'Lesson', 'body' => 'Content', 'content_type' => 'text', 'position' => 1, 'is_published' => true]);
        CourseEnrollment::create(['id' => (string) Str::ulid(), 'course_id' => $course->id, 'student_id' => $foreignStudent->id, 'status' => 'active', 'enrolled_by' => $manager->id, 'enrolled_at' => now()]);
        LessonProgress::create(['id' => (string) Str::ulid(), 'lesson_id' => $lesson->id, 'student_id' => $foreignStudent->id, 'updated_by' => $manager->id, 'completed_at' => now()]);
        $exam = Exam::create(['id' => (string) Str::ulid(), 'organization_id' => $selected->id, 'created_by' => $manager->id, 'title' => 'Tenant exam', 'audience' => [], 'duration_seconds' => 1800, 'attempt_limit' => 1, 'published' => true, 'status' => 'published']);
        ExamAttempt::create(['id' => (string) Str::ulid(), 'exam_id' => $exam->id, 'student_id' => $foreignStudent->id, 'attempt_number' => 1, 'started_at' => now()->subMinute(), 'deadline_at' => now()->addMinutes(29), 'submitted_at' => now(), 'status' => 'graded', 'score' => 9, 'question_order' => [], 'option_order' => []]);
        $headers = ['X-Organization-ID' => $selected->id, 'X-Organization-Role' => 'school_manager'];
        $this->actingAs($manager)->withHeaders($headers)->getJson('/api/reports/learning')->assertOk()->assertJsonPath('summary.courses', 1)->assertJsonPath('summary.active_enrollments', 0)->assertJsonPath('summary.completed_lesson_records', 0)->assertJsonPath('rows.0.active_enrollments', 0)->assertJsonPath('rows.0.completed_lesson_records', 0);
        $this->actingAs($manager)->withHeaders($headers)->getJson('/api/reports/exams')->assertOk()->assertJsonPath('summary.attempts', 0)->assertJsonMissing(['student' => 'Foreign Learner'])->assertJsonMissing(['student_number' => 'FOREIGN-LEARN-1']);
        $this->actingAs($manager)->withHeaders($headers)->getJson('/api/reports/registrations')->assertOk()->assertJsonPath('rows.0.students', 0)->assertJsonPath('rows.0.documents', 0);
    }

    public function test_students_read_and_finance_view_all_permissions_expand_only_their_own_report_scope(): void
    {
        $org = $this->org('Permission scope school');
        $actor = $this->user('Delegated reporter');
        $studentOwner = $this->user('Learner');
        $this->member($org, $actor, 'staff');
        $this->member($org, $studentOwner, 'student');
        $student = $this->student($org, $studentOwner, 'SCOPE-1', 'Scoped');
        Invoice::create(['id' => (string) Str::ulid(), 'organization_id' => $org->id, 'student_id' => $student->id, 'number' => 'SCOPE-INV', 'title' => 'Tuition', 'amount_rial' => 100000, 'paid_rial' => 0, 'status' => 'unpaid']);
        $headers = ['X-Organization-ID' => $org->id, 'X-Organization-Role' => 'staff'];
        $this->actingAs($actor)->withHeaders($headers)->getJson('/api/reports/students')->assertForbidden();
        $this->actingAs($actor)->withHeaders($headers)->getJson('/api/reports/finance')->assertForbidden();
        $actor->memberships()->where('organization_id', $org->id)->firstOrFail()->update(['permissions' => ['students.read' => true]]);
        $this->actingAs($actor)->withHeaders($headers)->getJson('/api/reports/students')->assertOk()->assertJsonPath('summary.visible_students', 1)->assertJsonFragment(['student_number' => 'SCOPE-1']);
        $this->actingAs($actor)->withHeaders($headers)->getJson('/api/reports/finance')->assertForbidden();
        $actor->memberships()->where('organization_id', $org->id)->firstOrFail()->update(['permissions' => ['finance.view_all' => true]]);
        $this->actingAs($actor)->withHeaders($headers)->getJson('/api/reports/students')->assertForbidden();
        $this->actingAs($actor)->withHeaders($headers)->getJson('/api/reports/finance')->assertOk()->assertJsonPath('summary.invoices', 1)->assertJsonFragment(['number' => 'SCOPE-INV']);
    }

    public function test_authorized_report_csv_is_bounded_and_prevents_spreadsheet_formula_execution(): void
    {
        $org = $this->org('CSV report school');
        $manager = $this->user('Manager');
        $this->member($org, $manager, 'organization_admin');
        $student = $this->student($org, $manager, '=2+2', 'Formula');
        $whitespaceFormula = $this->student($org, $manager, ' =1+1', 'Formula');
        Invoice::create(['id' => (string) Str::ulid(), 'organization_id' => $org->id, 'student_id' => $student->id, 'number' => 'INV-CSV', 'title' => 'Tuition', 'amount_rial' => 1000, 'paid_rial' => 0, 'status' => 'unpaid']);
        Invoice::create(['id' => (string) Str::ulid(), 'organization_id' => $org->id, 'student_id' => $whitespaceFormula->id, 'number' => 'INV-CSV-SPACE', 'title' => 'Tuition', 'amount_rial' => 1000, 'paid_rial' => 0, 'status' => 'unpaid']);
        $headers = ['X-Organization-ID' => $org->id, 'X-Organization-Role' => 'organization_admin'];
        $response = $this->actingAs($manager)->withHeaders($headers)->get('/api/reports/finance/export');
        $response->assertOk()->assertHeader('content-type', 'text/csv; charset=UTF-8');
        $csv = $response->streamedContent();
        $this->assertStringContainsString("'=2+2", $csv);
        $this->assertStringContainsString("' =1+1", $csv);
        $this->assertDatabaseHas('audit_events', ['organization_id' => $org->id, 'event_key' => 'report.exported']);

        $xlsx = $this->actingAs($manager)->withHeaders($headers)->get('/api/reports/finance/export-xlsx');
        $xlsx->assertOk()->assertHeader('content-type', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
        $this->assertStringStartsWith('PK', $xlsx->streamedContent());
        $this->assertDatabaseHas('audit_events', ['organization_id' => $org->id, 'event_key' => 'report.exported_xlsx']);
    }
}
