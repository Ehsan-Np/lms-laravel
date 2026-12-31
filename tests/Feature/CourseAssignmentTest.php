<?php

namespace Tests\Feature;

use App\Models\AssignmentSubmission;
use App\Models\Attachment;
use App\Models\Course;
use App\Models\CourseAssignment;
use App\Models\Organization;
use App\Models\OrganizationMembership;
use App\Models\Student;
use App\Models\User;
use App\Services\AuditLogger;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Mockery\MockInterface;
use Tests\TestCase;

class CourseAssignmentTest extends TestCase
{
    use RefreshDatabase;

    private function user(string $name): User
    {
        return User::create(['id' => (string) Str::ulid(), 'name' => $name, 'password' => 'long-test-password', 'status' => 'active', 'password_change_required' => false]);
    }

    private function member(Organization $org, User $user, string $role): void
    {
        OrganizationMembership::create(['id' => (string) Str::ulid(), 'organization_id' => $org->id, 'user_id' => $user->id, 'role_key' => $role, 'permissions' => [], 'status' => 'active']);
    }

    public function test_assignment_submission_rejects_assignment_ids_from_another_tenant(): void
    {
        $source = Organization::create(['id' => (string) Str::ulid(), 'name' => 'Assignment source', 'slug' => 'assignment-source-'.Str::lower(Str::random(7)), 'type' => 'school', 'status' => 'active']);
        $selected = Organization::create(['id' => (string) Str::ulid(), 'name' => 'Assignment selected', 'slug' => 'assignment-selected-'.Str::lower(Str::random(7)), 'type' => 'school', 'status' => 'active']);
        $learner = $this->user('Cross-tenant learner');
        $this->member($source, $learner, 'student');
        $this->member($selected, $learner, 'student');
        $student = Student::create(['id' => (string) Str::ulid(), 'organization_id' => $source->id, 'user_id' => $learner->id, 'student_number' => 'CROSS-AS-1', 'first_name' => 'Learner', 'last_name' => 'One', 'registration_status' => 'active']);
        $teacher = $this->user('Source teacher');
        $selectedTeacher = $this->user('Selected tenant teacher');
        $this->member($source, $teacher, 'teacher');
        $this->member($selected, $selectedTeacher, 'teacher');
        $course = Course::create(['id' => (string) Str::ulid(), 'organization_id' => $source->id, 'created_by' => $teacher->id, 'title' => 'Source course', 'audience' => [], 'status' => 'published', 'published_at' => now()]);
        $assignment = CourseAssignment::create(['id' => (string) Str::ulid(), 'course_id' => $course->id, 'created_by' => $teacher->id, 'title' => 'Source assignment', 'points' => 10, 'status' => 'published']);
        $foreignSubmission = AssignmentSubmission::create(['id' => (string) Str::ulid(), 'assignment_id' => $assignment->id, 'student_id' => $student->id, 'body' => 'Source submission', 'submitted_at' => now()]);
        $this->actingAs($learner)->withHeaders(['X-Organization-ID' => $selected->id, 'X-Organization-Role' => 'student'])->postJson('/api/assignments/'.$assignment->id.'/submit', ['body' => 'Cross-tenant attempt'])->assertNotFound();
        $selectedHeaders = ['X-Organization-ID' => $selected->id, 'X-Organization-Role' => 'teacher'];
        $this->actingAs($selectedTeacher)->withHeaders($selectedHeaders)->postJson('/api/assignment-submissions/'.$foreignSubmission->id.'/grade', ['score' => 10])->assertNotFound();
        $this->assertDatabaseHas('assignment_submissions', ['id' => $foreignSubmission->id, 'score' => null, 'graded_at' => null]);
        $this->assertDatabaseMissing('assignment_submissions', ['assignment_id' => $assignment->id, 'student_id' => $student->id, 'body' => 'Cross-tenant attempt']);
    }

    public function test_course_assignment_reads_and_grading_ignore_foreign_student_submissions_and_files(): void
    {
        $org = Organization::create(['id' => (string) Str::ulid(), 'name' => 'Assignment tenant', 'slug' => 'assignment-tenant-'.Str::lower(Str::random(7)), 'type' => 'school', 'status' => 'active']);
        $foreignOrg = Organization::create(['id' => (string) Str::ulid(), 'name' => 'Foreign assignment tenant', 'slug' => 'foreign-assignment-'.Str::lower(Str::random(7)), 'type' => 'school', 'status' => 'active']);
        $teacher = $this->user('Assignment teacher');
        $foreignStudentUser = $this->user('Foreign assignment learner');
        $this->member($org, $teacher, 'teacher');
        $course = Course::create(['id' => (string) Str::ulid(), 'organization_id' => $org->id, 'created_by' => $teacher->id, 'title' => 'Tenant course', 'audience' => [], 'status' => 'published', 'published_at' => now()]);
        $assignment = CourseAssignment::create(['id' => (string) Str::ulid(), 'course_id' => $course->id, 'created_by' => $teacher->id, 'title' => 'Tenant assignment', 'points' => 10, 'status' => 'published', 'published_at' => now()]);
        $foreignStudent = Student::create(['id' => (string) Str::ulid(), 'organization_id' => $foreignOrg->id, 'user_id' => $foreignStudentUser->id, 'student_number' => 'FOREIGN-SUBMISSION-1', 'first_name' => 'Foreign', 'last_name' => 'Learner', 'registration_status' => 'active']);
        $submission = AssignmentSubmission::create(['id' => (string) Str::ulid(), 'assignment_id' => $assignment->id, 'student_id' => $foreignStudent->id, 'body' => 'foreign private answer', 'submitted_at' => now()]);
        $file = Attachment::create(['id' => (string) Str::ulid(), 'organization_id' => $foreignOrg->id, 'uploader_id' => $foreignStudentUser->id, 'assignment_submission_id' => $submission->id, 'disk_path' => 'foreign-assignment/'.Str::ulid().'.pdf', 'original_name' => 'foreign-answer.pdf', 'mime_type' => 'application/pdf', 'size_bytes' => 128]);
        $headers = ['X-Organization-ID' => $org->id, 'X-Organization-Role' => 'teacher'];
        $this->actingAs($teacher)->withHeaders($headers)->getJson('/api/courses/'.$course->id.'/assignments')->assertOk()->assertJsonPath('data.0.submissions_count', 0);
        $this->actingAs($teacher)->withHeaders($headers)->getJson('/api/courses/'.$course->id.'/assignments/'.$assignment->id.'/submissions')->assertOk()->assertJsonPath('data.total', 0)->assertJsonMissing(['student_number' => 'FOREIGN-SUBMISSION-1'])->assertJsonMissing(['body' => 'foreign private answer'])->assertJsonMissing(['name' => 'foreign-answer.pdf']);
        $this->actingAs($teacher)->withHeaders($headers)->postJson('/api/assignment-submissions/'.$submission->id.'/grade', ['score' => 10, 'feedback' => 'must not change foreign record'])->assertNotFound();
        $this->assertDatabaseHas('assignment_submissions', ['id' => $submission->id, 'student_id' => $foreignStudent->id, 'score' => null, 'body' => 'foreign private answer']);
        $this->assertDatabaseHas('attachments', ['id' => $file->id, 'organization_id' => $foreignOrg->id, 'assignment_submission_id' => $submission->id]);
    }

    public function test_grading_rolls_back_if_audit_recording_fails(): void
    {
        $org = Organization::create(['id' => (string) Str::ulid(), 'name' => 'Audit grade school', 'slug' => 'audit-grade-'.Str::lower(Str::random(7)), 'type' => 'school', 'status' => 'active']);
        $teacher = $this->user('Grading teacher');
        $learner = $this->user('Grading learner');
        $this->member($org, $teacher, 'teacher');
        $this->member($org, $learner, 'student');
        $student = Student::create(['id' => (string) Str::ulid(), 'organization_id' => $org->id, 'user_id' => $learner->id, 'student_number' => 'AUDIT-GRADE-1', 'first_name' => 'Learner', 'last_name' => 'One', 'grade' => 'grade-7', 'registration_status' => 'active']);
        $course = Course::create(['id' => (string) Str::ulid(), 'organization_id' => $org->id, 'created_by' => $teacher->id, 'title' => 'Audit grade course', 'audience' => [], 'status' => 'published']);
        $assignment = CourseAssignment::create(['id' => (string) Str::ulid(), 'course_id' => $course->id, 'created_by' => $teacher->id, 'title' => 'Audit grade task', 'points' => 10, 'status' => 'published']);
        $submission = AssignmentSubmission::create(['id' => (string) Str::ulid(), 'assignment_id' => $assignment->id, 'student_id' => $student->id, 'body' => 'Submitted answer', 'submitted_at' => now()]);
        $this->mock(AuditLogger::class, fn (MockInterface $mock) => $mock->shouldReceive('record')->once()->andThrow(new \RuntimeException('audit unavailable')));
        $this->actingAs($teacher)->withHeaders(['X-Organization-ID' => $org->id, 'X-Organization-Role' => 'teacher'])->postJson('/api/assignment-submissions/'.$submission->id.'/grade', ['score' => 8, 'feedback' => 'Good'])->assertServerError();
        $this->assertDatabaseHas('assignment_submissions', ['id' => $submission->id, 'score' => null, 'feedback' => null, 'graded_at' => null, 'graded_by' => null]);
    }

    public function test_published_assignment_can_be_submitted_and_graded_and_then_locks_resubmission(): void
    {
        $org = Organization::create(['id' => (string) Str::ulid(), 'name' => 'School', 'slug' => 'assign-'.Str::lower(Str::random(8)), 'type' => 'school', 'status' => 'active']);
        $teacher = $this->user('Teacher');
        $learner = $this->user('Learner');
        $this->member($org, $teacher, 'teacher');
        $this->member($org, $learner, 'student');
        $student = Student::create(['id' => (string) Str::ulid(), 'organization_id' => $org->id, 'user_id' => $learner->id, 'student_number' => 'AS-1', 'first_name' => 'Learner', 'last_name' => 'One', 'grade' => 'grade-7', 'registration_status' => 'active']);
        $course = Course::create(['id' => (string) Str::ulid(), 'organization_id' => $org->id, 'created_by' => $teacher->id, 'title' => 'Writing', 'audience' => ['grade-7'], 'status' => 'published', 'published_at' => now()]);
        $managerHeaders = ['X-Organization-ID' => $org->id, 'X-Organization-Role' => 'teacher'];
        $created = $this->actingAs($teacher)->withHeaders($managerHeaders)->postJson('/api/courses/'.$course->id.'/assignments', ['title' => 'Short essay', 'instructions' => 'Write a paragraph', 'points' => 10, 'due_at' => now()->addDay()->toIso8601String()])->assertCreated();
        $assignment = $created->json('assignment.id');
        $draft = CourseAssignment::create(['id' => (string) Str::ulid(), 'course_id' => $course->id, 'created_by' => $teacher->id, 'title' => 'Unpublished', 'points' => 5, 'status' => 'draft']);
        $this->actingAs($teacher)->withHeaders($managerHeaders)->postJson('/api/courses/'.$course->id.'/assignments/'.$assignment.'/publish')->assertOk();
        $this->actingAs($teacher)->withHeaders($managerHeaders)->postJson('/api/courses/'.$course->id.'/enrollments', ['student_ids' => [$student->id]])->assertOk();
        $learnerHeaders = ['X-Organization-ID' => $org->id, 'X-Organization-Role' => 'student'];
        $list = $this->actingAs($learner)->withHeaders($learnerHeaders)->getJson('/api/courses/'.$course->id.'/assignments')->assertOk()->assertJsonCount(1, 'data');
        $this->assertSame($assignment, $list->json('data.0.id'));
        $this->assertNotSame($draft->id, $list->json('data.0.id'));
        $submitted = $this->actingAs($learner)->withHeaders($learnerHeaders)->postJson('/api/assignments/'.$assignment.'/submit', ['body' => 'A thoughtful paragraph.'])->assertCreated();
        $submission = $submitted->json('submission.id');
        $this->actingAs($teacher)->withHeaders($managerHeaders)->getJson('/api/courses/'.$course->id.'/assignments/'.$assignment.'/submissions')->assertOk()->assertJsonPath('data.data.0.body', 'A thoughtful paragraph.');
        $this->actingAs($teacher)->withHeaders($managerHeaders)->postJson('/api/assignment-submissions/'.$submission.'/grade', ['score' => 8, 'feedback' => 'Good work.'])->assertOk()->assertJsonPath('submission.score', '8.00');
        $this->actingAs($teacher)->withHeaders($managerHeaders)->getJson('/api/courses/'.$course->id.'/analytics')->assertOk()->assertJsonPath('summary.average_course_grade_percent', 80)->assertJsonPath('students.0.course_grade_percent', 80);
        $this->actingAs($learner)->withHeaders($learnerHeaders)->postJson('/api/assignments/'.$assignment.'/submit', ['body' => 'Changed after grade'])->assertStatus(409);
        $this->assertDatabaseHas('assignment_submissions', ['id' => $submission, 'student_id' => $student->id, 'score' => '8.00']);
    }
}
