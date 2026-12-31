<?php

namespace Tests\Feature;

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

class ExamAttemptSafetyTest extends TestCase
{
    use RefreshDatabase;

    private function user(string $name): User
    {
        return User::create(['id' => (string) Str::ulid(), 'name' => $name, 'password' => 'long-test-password', 'status' => 'active', 'password_change_required' => false]);
    }

    private function setupExam(): array
    {
        $org = Organization::create(['id' => (string) Str::ulid(), 'name' => 'Exam safety', 'slug' => 'exam-safe-'.Str::lower(Str::random(7)), 'type' => 'school', 'status' => 'active']);
        $studentUser = $this->user('Learner');
        $teacher = $this->user('Teacher');
        OrganizationMembership::create(['id' => (string) Str::ulid(), 'organization_id' => $org->id, 'user_id' => $studentUser->id, 'role_key' => 'student', 'permissions' => [], 'status' => 'active']);
        OrganizationMembership::create(['id' => (string) Str::ulid(), 'organization_id' => $org->id, 'user_id' => $teacher->id, 'role_key' => 'teacher', 'permissions' => [], 'status' => 'active']);
        $student = Student::create(['id' => (string) Str::ulid(), 'organization_id' => $org->id, 'user_id' => $studentUser->id, 'student_number' => 'SAFE-1', 'first_name' => 'Learner', 'last_name' => 'One', 'grade' => 'grade-8', 'registration_status' => 'active']);
        $exam = Exam::create(['id' => (string) Str::ulid(), 'organization_id' => $org->id, 'created_by' => $teacher->id, 'title' => 'Safe exam', 'audience' => [], 'duration_seconds' => 3600, 'attempt_limit' => 1, 'shuffle_questions' => false, 'shuffle_options' => false, 'published' => true, 'status' => 'published']);
        $question = ExamQuestion::create(['id' => (string) Str::ulid(), 'exam_id' => $exam->id, 'type' => 'single_choice', 'prompt' => 'Choose A', 'options' => [['key' => 'A', 'text' => 'A'], ['key' => 'B', 'text' => 'B']], 'answer_key' => json_encode('A'), 'points' => 5, 'position' => 1]);

        return [$org, $studentUser, $student, $exam, $question, $teacher];
    }

    public function test_exam_results_print_and_xlsx_are_limited_to_the_exam_owner(): void
    {
        [$org,$studentUser,$student,$exam,$question,$teacher] = $this->setupExam();
        ExamAttempt::create(['id' => (string) Str::ulid(), 'exam_id' => $exam->id, 'student_id' => $student->id, 'attempt_number' => 1, 'started_at' => now()->subMinutes(10), 'deadline_at' => now()->addMinutes(50), 'submitted_at' => now(), 'status' => 'graded', 'score' => 4, 'question_order' => [$question->id], 'option_order' => []]);
        $teacherHeaders = ['X-Organization-ID' => $org->id, 'X-Organization-Role' => 'teacher'];

        $this->actingAs($teacher)->withHeaders($teacherHeaders)
            ->getJson('/api/exams/'.$exam->id.'/results/print-data')
            ->assertOk()->assertJsonPath('title', 'نتایج آزمون · Safe exam')->assertJsonCount(1, 'rows')
            ->assertJsonPath('rows.0.student_name', 'Learner One · SAFE-1')->assertJsonPath('rows.0.status', 'graded');

        $this->actingAs($teacher)->withHeaders($teacherHeaders)
            ->get('/api/exams/'.$exam->id.'/results/export-xlsx')
            ->assertOk()->assertHeader('content-type', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
        $this->assertDatabaseHas('audit_events', ['organization_id' => $org->id, 'event_key' => 'exam.results.exported_xlsx']);

        $studentHeaders = ['X-Organization-ID' => $org->id, 'X-Organization-Role' => 'student'];
        $this->actingAs($studentUser)->withHeaders($studentHeaders)
            ->getJson('/api/exams/'.$exam->id.'/results/print-data')->assertForbidden();
    }

    public function test_repeated_start_returns_the_same_in_progress_attempt(): void
    {
        [$org,$user,$student,$exam] = $this->setupExam();
        $headers = ['X-Organization-ID' => $org->id, 'X-Organization-Role' => 'student'];
        $first = $this->actingAs($user)->withHeaders($headers)->postJson('/api/exams/'.$exam->id.'/attempts')->assertOk();
        $second = $this->actingAs($user)->withHeaders($headers)->postJson('/api/exams/'.$exam->id.'/attempts')->assertOk();
        $this->assertSame($first->json('attempt_id'), $second->json('attempt_id'));
        $this->assertSame(1, ExamAttempt::where('exam_id', $exam->id)->where('student_id', $student->id)->count());
    }

    public function test_student_mutations_cannot_reach_an_attempt_linked_to_another_tenant_exam(): void
    {
        [$org,$user,$student,$exam] = $this->setupExam();
        $foreignOrg = Organization::create(['id' => (string) Str::ulid(), 'name' => 'Foreign exam tenant', 'slug' => 'foreign-exam-'.Str::lower(Str::random(7)), 'type' => 'school', 'status' => 'active']);
        $foreignExam = Exam::create(['id' => (string) Str::ulid(), 'organization_id' => $foreignOrg->id, 'created_by' => $user->id, 'title' => 'Foreign exam', 'audience' => [], 'duration_seconds' => 3600, 'attempt_limit' => 1, 'published' => true, 'status' => 'published']);
        $foreignQuestion = ExamQuestion::create(['id' => (string) Str::ulid(), 'exam_id' => $foreignExam->id, 'type' => 'single_choice', 'prompt' => 'Foreign prompt', 'options' => [['key' => 'A', 'text' => 'A']], 'answer_key' => json_encode('A'), 'points' => 5, 'position' => 1]);
        $attempt = ExamAttempt::create(['id' => (string) Str::ulid(), 'exam_id' => $foreignExam->id, 'student_id' => $student->id, 'attempt_number' => 1, 'started_at' => now(), 'deadline_at' => now()->addHour(), 'status' => 'in_progress', 'question_order' => [$foreignQuestion->id], 'option_order' => []]);
        $headers = ['X-Organization-ID' => $org->id, 'X-Organization-Role' => 'student'];
        $this->actingAs($user)->withHeaders($headers)->postJson('/api/exam-attempts/'.$attempt->id.'/navigate', ['action' => 'next'])->assertNotFound();
        $this->actingAs($user)->withHeaders($headers)->putJson('/api/exam-attempts/'.$attempt->id.'/answers', ['question_id' => $foreignQuestion->id, 'answer' => 'A'])->assertNotFound();
        $this->actingAs($user)->withHeaders($headers)->postJson('/api/exam-attempts/'.$attempt->id.'/submit')->assertNotFound();
        $this->assertDatabaseHas('exam_attempts', ['id' => $attempt->id, 'exam_id' => $foreignExam->id, 'student_id' => $student->id, 'status' => 'in_progress']);
        $this->assertDatabaseMissing('exam_answers', ['attempt_id' => $attempt->id]);
        $this->assertSame(0, (int) $attempt->fresh()->current_question_index);
    }

    public function test_expired_exam_command_skips_attempts_mislinked_to_foreign_tenant_students(): void
    {
        [$org,,$student,$exam,$question] = $this->setupExam();
        $foreignOrg = Organization::create(['id' => (string) Str::ulid(), 'name' => 'Foreign expired attempt tenant', 'slug' => 'foreign-expired-'.Str::lower(Str::random(7)), 'type' => 'school', 'status' => 'active']);
        $foreignUser = $this->user('Foreign expired learner');
        $foreignStudent = Student::create(['id' => (string) Str::ulid(), 'organization_id' => $foreignOrg->id, 'user_id' => $foreignUser->id, 'student_number' => 'FOREIGN-EXPIRED-1', 'first_name' => 'Foreign', 'last_name' => 'Learner', 'registration_status' => 'active']);
        $attempt = ExamAttempt::create(['id' => (string) Str::ulid(), 'exam_id' => $exam->id, 'student_id' => $foreignStudent->id, 'attempt_number' => 1, 'started_at' => now()->subHours(2), 'deadline_at' => now()->subHour(), 'status' => 'in_progress', 'question_order' => [$question->id], 'option_order' => []]);
        $this->artisan('exams:auto-submit-expired')->assertExitCode(0);
        $this->assertDatabaseHas('exam_attempts', ['id' => $attempt->id, 'exam_id' => $exam->id, 'student_id' => $foreignStudent->id, 'status' => 'in_progress', 'submitted_at' => null]);
        $this->assertDatabaseMissing('lms_notifications', ['recipient_id' => $foreignUser->id, 'event_key' => 'exam.graded']);
    }

    public function test_answer_saves_are_limited_to_valid_options_and_closed_attempts(): void
    {
        [$org,$user,$student,$exam,$question] = $this->setupExam();
        $headers = ['X-Organization-ID' => $org->id, 'X-Organization-Role' => 'student'];
        $started = $this->actingAs($user)->withHeaders($headers)->postJson('/api/exams/'.$exam->id.'/attempts')->assertOk();
        $attemptId = $started->json('attempt_id');
        $this->actingAs($user)->withHeaders($headers)->putJson('/api/exam-attempts/'.$attemptId.'/answers', ['question_id' => $question->id, 'answer' => 'C'])->assertUnprocessable();
        $this->actingAs($user)->withHeaders($headers)->putJson('/api/exam-attempts/'.$attemptId.'/answers', ['question_id' => $question->id, 'answer' => 'A'])->assertOk()->assertJsonPath('saved', true);
        $this->assertDatabaseHas('exam_answers', ['attempt_id' => $attemptId, 'question_id' => $question->id]);
        ExamAttempt::whereKey($attemptId)->update(['status' => 'submitted']);
        $this->actingAs($user)->withHeaders($headers)->putJson('/api/exam-attempts/'.$attemptId.'/answers', ['question_id' => $question->id, 'answer' => 'B'])->assertStatus(409);
        $this->assertDatabaseHas('exam_answers', ['attempt_id' => $attemptId, 'question_id' => $question->id]);
    }
}
