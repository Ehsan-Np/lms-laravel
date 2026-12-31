<?php

namespace Tests\Feature;

use App\Models\AssignmentSubmission;
use App\Models\Course;
use App\Models\CourseAssignment;
use App\Models\CourseLesson;
use App\Models\Exam;
use App\Models\ExamAttempt;
use App\Models\ExamQuestion;
use App\Models\Organization;
use App\Models\OrganizationMembership;
use App\Models\Student;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

class TenantLearningEndpointIsolationTest extends TestCase
{
    use RefreshDatabase;

    private function organization(string $suffix): Organization
    {
        return Organization::create(['id' => (string) Str::ulid(), 'name' => 'Tenant '.$suffix, 'slug' => 'tenant-'.$suffix.'-'.Str::lower(Str::random(6)), 'type' => 'school', 'status' => 'active']);
    }

    private function user(string $name): User
    {
        return User::create(['id' => (string) Str::ulid(), 'name' => $name, 'password' => 'long-test-password', 'status' => 'active', 'password_change_required' => false]);
    }

    private function teacher(Organization $organization, User $user): void
    {
        OrganizationMembership::create(['id' => (string) Str::ulid(), 'organization_id' => $organization->id, 'user_id' => $user->id, 'role_key' => 'teacher', 'permissions' => [], 'status' => 'active']);
    }

    public function test_foreign_course_and_assignment_identifiers_are_hidden_across_learning_handlers(): void
    {
        $source = $this->organization('source');
        $selected = $this->organization('selected');
        $actor = $this->user('Cross-tenant teacher');
        $this->teacher($source, $actor);
        $this->teacher($selected, $actor);
        $student = Student::create(['id' => (string) Str::ulid(), 'organization_id' => $source->id, 'student_number' => 'TENANT-SOURCE-STUDENT', 'first_name' => 'Source', 'last_name' => 'Learner', 'grade' => 'grade-7', 'registration_status' => 'active']);
        $course = Course::create(['id' => (string) Str::ulid(), 'organization_id' => $source->id, 'created_by' => $actor->id, 'title' => 'Source-only course', 'audience' => ['grade-7'], 'status' => 'published', 'published_at' => now()]);
        $lesson = CourseLesson::create(['id' => (string) Str::ulid(), 'course_id' => $course->id, 'title' => 'Source lesson', 'content_type' => 'text', 'body' => 'Private source content', 'position' => 1, 'is_published' => true]);
        $assignment = CourseAssignment::create(['id' => (string) Str::ulid(), 'course_id' => $course->id, 'created_by' => $actor->id, 'title' => 'Source-only assignment', 'points' => 10, 'status' => 'published', 'published_at' => now()]);
        $submission = AssignmentSubmission::create(['id' => (string) Str::ulid(), 'assignment_id' => $assignment->id, 'student_id' => $student->id, 'body' => 'private source answer', 'submitted_at' => now()]);
        $headers = ['X-Organization-ID' => $selected->id, 'X-Organization-Role' => 'teacher'];

        $this->actingAs($actor)->withHeaders($headers)->getJson('/api/courses/'.$course->id)->assertNotFound();
        $this->actingAs($actor)->withHeaders($headers)->getJson('/api/courses/'.$course->id.'/analytics')->assertNotFound();
        $this->actingAs($actor)->withHeaders($headers)->getJson('/api/courses/'.$course->id.'/revisions')->assertNotFound();
        $this->actingAs($actor)->withHeaders($headers)->getJson('/api/courses/'.$course->id.'/assignments')->assertNotFound();
        $this->actingAs($actor)->withHeaders($headers)->getJson('/api/courses/'.$course->id.'/assignments/'.$assignment->id.'/submissions')->assertNotFound();
        $this->actingAs($actor)->withHeaders($headers)->patchJson('/api/courses/'.$course->id, ['title' => 'Cross-tenant update'])->assertNotFound();
        $this->actingAs($actor)->withHeaders($headers)->postJson('/api/courses/'.$course->id.'/publish')->assertNotFound();
        $this->actingAs($actor)->withHeaders($headers)->postJson('/api/courses/'.$course->id.'/lessons/'.$lesson->id.'/progress', ['completed' => true, 'student_id' => $student->id])->assertNotFound();
        $this->actingAs($actor)->withHeaders($headers)->postJson('/api/assignments/'.$assignment->id.'/submit', ['student_id' => $student->id, 'body' => 'Cross-tenant submission'])->assertNotFound();
        $this->actingAs($actor)->withHeaders($headers)->postJson('/api/assignment-submissions/'.$submission->id.'/grade', ['score' => 10])->assertNotFound();
        $this->actingAs($actor)->withHeaders($headers)->getJson('/api/reports/options?resource=courses')->assertOk()->assertJsonMissing(['id' => $course->id]);
        $this->actingAs($actor)->withHeaders($headers)->getJson('/api/reports/learning?course_id='.$course->id)->assertOk()->assertJsonMissing(['course' => 'Source-only course']);
        $this->assertDatabaseHas('courses', ['id' => $course->id, 'organization_id' => $source->id, 'title' => 'Source-only course']);
        $this->assertDatabaseHas('assignment_submissions', ['id' => $submission->id, 'body' => 'private source answer', 'score' => null]);
    }

    public function test_calendar_reports_and_exam_handlers_never_resolve_foreign_tenant_exam_ids(): void
    {
        $source = $this->organization('exam-source');
        $selected = $this->organization('exam-selected');
        $actor = $this->user('Cross-tenant examiner');
        $this->teacher($source, $actor);
        $this->teacher($selected, $actor);
        $exam = Exam::create(['id' => (string) Str::ulid(), 'organization_id' => $source->id, 'created_by' => $actor->id, 'title' => 'Foreign tenant exam', 'audience' => [], 'duration_seconds' => 1800, 'attempt_limit' => 1, 'published' => true, 'status' => 'published', 'opens_at' => now()->addDays(2), 'closes_at' => now()->addDays(2)->addHour()]);
        $question = ExamQuestion::create(['id' => (string) Str::ulid(), 'exam_id' => $exam->id, 'type' => 'essay', 'prompt' => 'Foreign private question', 'points' => 5, 'position' => 1]);
        $student = Student::create(['id' => (string) Str::ulid(), 'organization_id' => $source->id, 'student_number' => 'TENANT-EXAM-STUDENT', 'first_name' => 'Foreign', 'last_name' => 'Student', 'grade' => 'grade-7', 'registration_status' => 'active']);
        $attempt = ExamAttempt::create(['id' => (string) Str::ulid(), 'exam_id' => $exam->id, 'student_id' => $student->id, 'attempt_number' => 1, 'started_at' => now(), 'deadline_at' => now()->addHour(), 'status' => 'pending_grading', 'question_order' => [$question->id], 'option_order' => []]);
        $headers = ['X-Organization-ID' => $selected->id, 'X-Organization-Role' => 'teacher'];

        $this->actingAs($actor)->withHeaders($headers)->getJson('/api/exams/'.$exam->id)->assertNotFound();
        $this->actingAs($actor)->withHeaders($headers)->getJson('/api/exams/'.$exam->id.'/results')->assertNotFound();
        $this->actingAs($actor)->withHeaders($headers)->postJson('/api/exams/'.$exam->id.'/publish')->assertNotFound();
        $this->actingAs($actor)->withHeaders($headers)->postJson('/api/exam-attempts/'.$attempt->id.'/grade', ['answers' => [['question_id' => $question->id, 'points_awarded' => 5]]])->assertNotFound();
        $from = now()->toDateString();
        $to = now()->addDays(30)->toDateString();
        $this->actingAs($actor)->withHeaders($headers)->getJson('/api/calendar?from='.$from.'&to='.$to)->assertOk()->assertJsonMissing(['title' => 'Foreign tenant exam']);
        $this->actingAs($actor)->withHeaders($headers)->getJson('/api/reports/options?resource=exams')->assertOk()->assertJsonMissing(['id' => $exam->id]);
        $this->actingAs($actor)->withHeaders($headers)->getJson('/api/reports/exams?exam_id='.$exam->id)->assertOk()->assertJsonPath('summary.attempts', 0)->assertJsonMissing(['exam' => 'Foreign tenant exam']);
        $this->assertDatabaseHas('exam_attempts', ['id' => $attempt->id, 'status' => 'pending_grading', 'score' => null]);
    }
}
