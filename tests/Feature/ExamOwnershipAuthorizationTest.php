<?php

namespace Tests\Feature;

use App\Models\BotConnection;
use App\Models\Exam;
use App\Models\ExamAnswer;
use App\Models\ExamAttempt;
use App\Models\ExamQuestion;
use App\Models\Family;
use App\Models\FamilyGuardian;
use App\Models\Organization;
use App\Models\OrganizationMembership;
use App\Models\Student;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

class ExamOwnershipAuthorizationTest extends TestCase
{
    use RefreshDatabase;

    private function user(string $name): User
    {
        return User::create(['id' => (string) Str::ulid(), 'name' => $name, 'password' => 'long-test-password', 'status' => 'active', 'password_change_required' => false]);
    }

    private function organization(): Organization
    {
        return Organization::create(['id' => (string) Str::ulid(), 'name' => 'Exam school', 'slug' => 'exam-'.Str::lower(Str::random(8)), 'type' => 'school', 'status' => 'active']);
    }

    public function test_published_exam_audience_student_identifiers_are_hidden_from_students_and_guardians(): void
    {
        $org = $this->organization();
        $teacher = $this->user('Exam teacher');
        $studentUser = $this->user('Target student');
        $guardian = $this->user('Guardian');
        $otherUser = $this->user('Other student');
        foreach ([[$teacher, 'teacher'], [$studentUser, 'student'], [$guardian, 'guardian'], [$otherUser, 'student']] as [$user,$role]) {
            OrganizationMembership::create(['id' => (string) Str::ulid(), 'organization_id' => $org->id, 'user_id' => $user->id, 'role_key' => $role, 'permissions' => [], 'status' => 'active']);
        }
        $family = Family::create(['id' => (string) Str::ulid(), 'organization_id' => $org->id, 'created_by' => $guardian->id, 'title' => 'Exam audience family', 'registration_status' => 'approved']);
        FamilyGuardian::create(['id' => (string) Str::ulid(), 'family_id' => $family->id, 'user_id' => $guardian->id, 'name' => 'Guardian', 'relationship' => 'parent', 'is_primary' => true, 'is_deceased' => false, 'verification_status' => 'otp_verified']);
        BotConnection::create(['id' => (string) Str::ulid(), 'organization_id' => $org->id, 'user_id' => $guardian->id, 'platform' => 'telegram', 'external_chat_id' => 'exam-audience-chat', 'status' => 'active', 'connected_at' => now()]);
        $student = Student::create(['id' => (string) Str::ulid(), 'organization_id' => $org->id, 'family_id' => $family->id, 'user_id' => $studentUser->id, 'student_number' => 'AUDIENCE-EXAM-1', 'first_name' => 'Target', 'last_name' => 'Student', 'grade' => 'grade-7', 'registration_status' => 'active']);
        $other = Student::create(['id' => (string) Str::ulid(), 'organization_id' => $org->id, 'user_id' => $otherUser->id, 'student_number' => 'AUDIENCE-EXAM-2', 'first_name' => 'Other', 'last_name' => 'Student', 'grade' => 'grade-8', 'registration_status' => 'active']);
        $exam = Exam::create(['id' => (string) Str::ulid(), 'organization_id' => $org->id, 'created_by' => $teacher->id, 'title' => 'Individual assessment', 'audience' => [$student->id, $other->id], 'duration_seconds' => 1800, 'attempt_limit' => 1, 'published' => true, 'status' => 'published']);
        $studentHeaders = ['X-Organization-ID' => $org->id, 'X-Organization-Role' => 'student'];
        $this->actingAs($studentUser)->withHeaders($studentHeaders)->getJson('/api/exams')->assertOk()->assertJsonFragment(['title' => 'Individual assessment'])->assertJsonMissingPath('data.0.audience')->assertJsonMissing(['audience' => [$student->id, $other->id]]);
        $guardianHeaders = ['X-Organization-ID' => $org->id, 'X-Organization-Role' => 'guardian'];
        $this->actingAs($guardian)->withHeaders($guardianHeaders)->getJson('/api/exams')->assertOk()->assertJsonFragment(['title' => 'Individual assessment'])->assertJsonMissingPath('data.0.audience')->assertJsonMissing(['audience' => [$student->id, $other->id]]);
    }

    public function test_exam_index_uses_the_selected_role_for_accounts_that_are_both_student_and_teacher(): void
    {
        $org = $this->organization();
        $user = $this->user('Dual-role teacher and student');
        foreach (['teacher', 'student'] as $role) {
            OrganizationMembership::create(['id' => (string) Str::ulid(), 'organization_id' => $org->id, 'user_id' => $user->id, 'role_key' => $role, 'permissions' => [], 'status' => 'active']);
        }
        Student::create(['id' => (string) Str::ulid(), 'organization_id' => $org->id, 'user_id' => $user->id, 'student_number' => 'DUAL-ROLE-1', 'first_name' => 'Dual', 'last_name' => 'Role', 'grade' => 'grade-7', 'registration_status' => 'active']);
        $draft = Exam::create(['id' => (string) Str::ulid(), 'organization_id' => $org->id, 'created_by' => $user->id, 'title' => 'Teacher draft exam', 'duration_seconds' => 1800, 'attempt_limit' => 1, 'published' => false, 'status' => 'draft']);
        $published = Exam::create(['id' => (string) Str::ulid(), 'organization_id' => $org->id, 'created_by' => $user->id, 'title' => 'Student published exam', 'audience' => ['grade-7'], 'duration_seconds' => 1800, 'attempt_limit' => 1, 'published' => true, 'status' => 'published']);

        $this->actingAs($user)->withHeaders(['X-Organization-ID' => $org->id, 'X-Organization-Role' => 'teacher'])->getJson('/api/exams')->assertOk()->assertJsonFragment(['title' => 'Teacher draft exam'])->assertJsonFragment(['title' => 'Student published exam']);
        $this->actingAs($user)->withHeaders(['X-Organization-ID' => $org->id, 'X-Organization-Role' => 'student'])->getJson('/api/exams')->assertOk()->assertJsonMissing(['title' => 'Teacher draft exam'])->assertJsonFragment(['title' => 'Student published exam'])->assertJsonMissingPath('data.0.audience');
    }

    public function test_exams_manage_grants_staff_access_to_another_owners_exam_only_when_assigned(): void
    {
        $org = $this->organization();
        $owner = $this->user('Exam owner');
        $delegate = $this->user('Exam delegate');
        OrganizationMembership::create(['id' => (string) Str::ulid(), 'organization_id' => $org->id, 'user_id' => $owner->id, 'role_key' => 'teacher', 'permissions' => [], 'status' => 'active']);
        $delegateMembership = OrganizationMembership::create(['id' => (string) Str::ulid(), 'organization_id' => $org->id, 'user_id' => $delegate->id, 'role_key' => 'staff', 'permissions' => [], 'status' => 'active']);
        $exam = Exam::create(['id' => (string) Str::ulid(), 'organization_id' => $org->id, 'created_by' => $owner->id, 'title' => 'Delegated exam', 'duration_seconds' => 1800, 'attempt_limit' => 1, 'published' => false, 'status' => 'draft']);
        ExamQuestion::create(['id' => (string) Str::ulid(), 'exam_id' => $exam->id, 'type' => 'essay', 'prompt' => 'Explain the method', 'points' => 5, 'position' => 1]);
        $headers = ['X-Organization-ID' => $org->id, 'X-Organization-Role' => 'staff'];
        $this->actingAs($delegate)->withHeaders($headers)->getJson('/api/exams/'.$exam->id)->assertForbidden();
        $this->actingAs($delegate)->withHeaders($headers)->postJson('/api/exams/'.$exam->id.'/publish')->assertForbidden();
        $delegateMembership->update(['permissions' => ['exams.manage' => true]]);
        $this->actingAs($delegate)->withHeaders($headers)->getJson('/api/exams/'.$exam->id)->assertOk()->assertJsonPath('questions.0.prompt', 'Explain the method');
        $this->actingAs($delegate)->withHeaders($headers)->postJson('/api/exams/'.$exam->id.'/publish')->assertOk()->assertJsonPath('exam.status', 'published');
    }

    public function test_exam_attempt_cannot_be_graded_from_another_tenant_context(): void
    {
        $source = $this->organization();
        $selected = $this->organization();
        $actor = $this->user('Cross-tenant teacher');
        foreach ([$source, $selected] as $org) {
            OrganizationMembership::create(['id' => (string) Str::ulid(), 'organization_id' => $org->id, 'user_id' => $actor->id, 'role_key' => 'teacher', 'permissions' => [], 'status' => 'active']);
        }
        $studentUser = $this->user('Source learner');
        $student = Student::create(['id' => (string) Str::ulid(), 'organization_id' => $source->id, 'user_id' => $studentUser->id, 'student_number' => 'CROSS-EXAM-1', 'first_name' => 'Source', 'last_name' => 'Learner', 'registration_status' => 'active']);
        $exam = Exam::create(['id' => (string) Str::ulid(), 'organization_id' => $source->id, 'created_by' => $actor->id, 'title' => 'Source exam', 'duration_seconds' => 3600, 'attempt_limit' => 1, 'published' => true, 'status' => 'published']);
        $question = ExamQuestion::create(['id' => (string) Str::ulid(), 'exam_id' => $exam->id, 'type' => 'essay', 'prompt' => 'Source question', 'points' => 10, 'position' => 1]);
        $attempt = ExamAttempt::create(['id' => (string) Str::ulid(), 'exam_id' => $exam->id, 'student_id' => $student->id, 'attempt_number' => 1, 'started_at' => now()->subMinute(), 'deadline_at' => now()->addHour(), 'status' => 'pending_grading', 'question_order' => [$question->id], 'option_order' => []]);
        ExamAnswer::create(['id' => (string) Str::ulid(), 'attempt_id' => $attempt->id, 'question_id' => $question->id, 'answer' => 'private response', 'saved_at' => now()]);
        $headers = ['X-Organization-ID' => $selected->id, 'X-Organization-Role' => 'teacher'];
        $this->actingAs($actor)->withHeaders($headers)->getJson('/api/exams/'.$exam->id)->assertNotFound();
        $this->actingAs($actor)->withHeaders($headers)->postJson('/api/exam-attempts/'.$attempt->id.'/grade', ['answers' => [['question_id' => $question->id, 'points_awarded' => 10]]])->assertNotFound();
        $this->assertDatabaseHas('exam_attempts', ['id' => $attempt->id, 'status' => 'pending_grading', 'score' => null]);
        $this->assertDatabaseHas('exam_answers', ['id' => ExamAnswer::where('attempt_id', $attempt->id)->value('id'), 'points_awarded' => null]);
    }

    public function test_exam_results_exclude_foreign_student_attempts_and_answers(): void
    {
        $org = $this->organization();
        $foreignOrg = $this->organization();
        $teacher = $this->user('Results teacher');
        $foreignUser = $this->user('Foreign student');
        OrganizationMembership::create(['id' => (string) Str::ulid(), 'organization_id' => $org->id, 'user_id' => $teacher->id, 'role_key' => 'teacher', 'permissions' => [], 'status' => 'active']);
        $exam = Exam::create(['id' => (string) Str::ulid(), 'organization_id' => $org->id, 'created_by' => $teacher->id, 'title' => 'Scoped results', 'duration_seconds' => 1800, 'attempt_limit' => 1, 'published' => true, 'status' => 'published']);
        $question = ExamQuestion::create(['id' => (string) Str::ulid(), 'exam_id' => $exam->id, 'type' => 'essay', 'prompt' => 'Local prompt', 'points' => 10, 'position' => 1]);
        $foreignStudent = Student::create(['id' => (string) Str::ulid(), 'organization_id' => $foreignOrg->id, 'user_id' => $foreignUser->id, 'student_number' => 'FOREIGN-RESULT-1', 'first_name' => 'Foreign', 'last_name' => 'Learner', 'registration_status' => 'active']);
        $attempt = ExamAttempt::create(['id' => (string) Str::ulid(), 'exam_id' => $exam->id, 'student_id' => $foreignStudent->id, 'attempt_number' => 1, 'started_at' => now()->subMinute(), 'deadline_at' => now()->addMinutes(29), 'status' => 'pending_grading', 'question_order' => [$question->id], 'option_order' => []]);
        ExamAnswer::create(['id' => (string) Str::ulid(), 'attempt_id' => $attempt->id, 'question_id' => $question->id, 'answer' => 'secret foreign response', 'saved_at' => now()]);
        $headers = ['X-Organization-ID' => $org->id, 'X-Organization-Role' => 'teacher'];
        $this->actingAs($teacher)->withHeaders($headers)->getJson('/api/exams/'.$exam->id.'/results')->assertOk()->assertJsonPath('attempts.total', 0)->assertJsonMissing(['student_number' => 'FOREIGN-RESULT-1'])->assertJsonMissing(['answer' => 'secret foreign response']);
        $this->actingAs($teacher)->withHeaders($headers)->postJson('/api/exam-attempts/'.$attempt->id.'/grade', ['answers' => [['question_id' => $question->id, 'points_awarded' => 10]]])->assertNotFound();
        $this->assertDatabaseHas('exam_attempts', ['id' => $attempt->id, 'student_id' => $foreignStudent->id, 'status' => 'pending_grading']);
        $this->assertDatabaseHas('exam_answers', ['attempt_id' => $attempt->id, 'answer' => '"secret foreign response"']);
    }

    public function test_student_attempt_detail_omits_answer_rows_linked_to_a_foreign_exam_question(): void
    {
        $org = $this->organization();
        $foreignOrg = $this->organization();
        $studentUser = $this->user('Local attempt student');
        $teacher = $this->user('Exam grader');
        $foreignGuardian = $this->user('Foreign family guardian');
        $foreignFamily = Family::create(['id' => (string) Str::ulid(), 'organization_id' => $foreignOrg->id, 'created_by' => $foreignGuardian->id, 'title' => 'Foreign family', 'registration_status' => 'approved']);
        FamilyGuardian::create(['id' => (string) Str::ulid(), 'family_id' => $foreignFamily->id, 'user_id' => $foreignGuardian->id, 'name' => 'Foreign guardian', 'relationship' => 'mother', 'is_primary' => true, 'is_deceased' => false]);
        OrganizationMembership::create(['id' => (string) Str::ulid(), 'organization_id' => $org->id, 'user_id' => $studentUser->id, 'role_key' => 'student', 'permissions' => [], 'status' => 'active']);
        OrganizationMembership::create(['id' => (string) Str::ulid(), 'organization_id' => $org->id, 'user_id' => $teacher->id, 'role_key' => 'teacher', 'permissions' => [], 'status' => 'active']);
        $student = Student::create(['id' => (string) Str::ulid(), 'organization_id' => $org->id, 'family_id' => $foreignFamily->id, 'user_id' => $studentUser->id, 'student_number' => 'LOCAL-ATTEMPT-ANSWER', 'first_name' => 'Local', 'last_name' => 'Student', 'registration_status' => 'active']);
        $exam = Exam::create(['id' => (string) Str::ulid(), 'organization_id' => $org->id, 'created_by' => $teacher->id, 'title' => 'Local exam', 'duration_seconds' => 1800, 'attempt_limit' => 1, 'published' => true, 'status' => 'published', 'show_correct_answers_after_submit' => false]);
        $localQuestion = ExamQuestion::create(['id' => (string) Str::ulid(), 'exam_id' => $exam->id, 'type' => 'essay', 'prompt' => 'Local safe question', 'points' => 10, 'position' => 1]);
        $foreignExam = Exam::create(['id' => (string) Str::ulid(), 'organization_id' => $foreignOrg->id, 'created_by' => $studentUser->id, 'title' => 'Foreign exam', 'duration_seconds' => 1800, 'attempt_limit' => 1, 'published' => true, 'status' => 'published']);
        $foreignQuestion = ExamQuestion::create(['id' => (string) Str::ulid(), 'exam_id' => $foreignExam->id, 'type' => 'essay', 'prompt' => 'Foreign private question prompt', 'answer_key' => 'private foreign rubric', 'points' => 10, 'position' => 1]);
        $attempt = ExamAttempt::create(['id' => (string) Str::ulid(), 'exam_id' => $exam->id, 'student_id' => $student->id, 'attempt_number' => 1, 'started_at' => now()->subMinute(), 'deadline_at' => now()->addMinutes(29), 'status' => 'pending_grading', 'question_order' => [$localQuestion->id], 'option_order' => []]);
        ExamAnswer::create(['id' => (string) Str::ulid(), 'attempt_id' => $attempt->id, 'question_id' => $localQuestion->id, 'answer' => 'local response', 'saved_at' => now()]);
        ExamAnswer::create(['id' => (string) Str::ulid(), 'attempt_id' => $attempt->id, 'question_id' => $foreignQuestion->id, 'answer' => 'foreign private student response', 'points_awarded' => 7, 'saved_at' => now()]);
        $headers = ['X-Organization-ID' => $org->id, 'X-Organization-Role' => 'student'];
        $this->actingAs($studentUser)->withHeaders($headers)->getJson('/api/exam-attempts/'.$attempt->id)->assertOk()->assertJsonCount(1, 'attempt.answers')->assertJsonPath('attempt.answers.0.prompt', 'Local safe question')->assertJsonMissing(['prompt' => 'Foreign private question prompt'])->assertJsonMissing(['answer' => 'foreign private student response'])->assertJsonMissing(['correct_answer' => 'private foreign rubric']);
        $teacherHeaders = ['X-Organization-ID' => $org->id, 'X-Organization-Role' => 'teacher'];
        $this->actingAs($teacher)->withHeaders($teacherHeaders)->postJson('/api/exam-attempts/'.$attempt->id.'/grade', ['answers' => [['question_id' => $localQuestion->id, 'points_awarded' => 4]]])->assertOk()->assertJsonPath('score', '4.00');
        $this->assertDatabaseHas('exam_attempts', ['id' => $attempt->id, 'score' => '4.00', 'status' => 'graded']);
        $this->assertDatabaseMissing('lms_notifications', ['recipient_id' => $foreignGuardian->id, 'event_key' => 'exam.graded']);
        $this->assertDatabaseHas('exam_answers', ['attempt_id' => $attempt->id, 'question_id' => $foreignQuestion->id, 'answer' => '"foreign private student response"']);
    }

    public function test_exam_publication_and_submission_do_not_notify_a_foreign_linked_family(): void
    {
        $org = $this->organization();
        $foreignOrg = $this->organization();
        $teacher = $this->user('Local exam teacher');
        $studentUser = $this->user('Local student account');
        $foreignGuardian = $this->user('Foreign guardian account');
        OrganizationMembership::create(['id' => (string) Str::ulid(), 'organization_id' => $org->id, 'user_id' => $teacher->id, 'role_key' => 'teacher', 'permissions' => [], 'status' => 'active']);
        OrganizationMembership::create(['id' => (string) Str::ulid(), 'organization_id' => $org->id, 'user_id' => $studentUser->id, 'role_key' => 'student', 'permissions' => [], 'status' => 'active']);
        $foreignFamily = Family::create(['id' => (string) Str::ulid(), 'organization_id' => $foreignOrg->id, 'created_by' => $foreignGuardian->id, 'title' => 'Foreign family', 'registration_status' => 'approved']);
        FamilyGuardian::create(['id' => (string) Str::ulid(), 'family_id' => $foreignFamily->id, 'user_id' => $foreignGuardian->id, 'name' => 'Foreign guardian', 'relationship' => 'mother', 'is_primary' => true, 'is_deceased' => false]);
        $student = Student::create(['id' => (string) Str::ulid(), 'organization_id' => $org->id, 'family_id' => $foreignFamily->id, 'user_id' => $studentUser->id, 'student_number' => 'LOCAL-WRONG-FAMILY', 'first_name' => 'Local', 'last_name' => 'Student', 'registration_status' => 'active']);
        $exam = Exam::create(['id' => (string) Str::ulid(), 'organization_id' => $org->id, 'created_by' => $teacher->id, 'title' => 'Local tenant assessment', 'duration_seconds' => 1800, 'attempt_limit' => 1, 'published' => false, 'status' => 'draft', 'allow_skip_unanswered' => true]);
        $question = ExamQuestion::create(['id' => (string) Str::ulid(), 'exam_id' => $exam->id, 'type' => 'single_choice', 'prompt' => 'Choose A', 'options' => [['key' => 'A', 'text' => 'A']], 'answer_key' => json_encode('A'), 'points' => 5, 'position' => 1]);
        $teacherHeaders = ['X-Organization-ID' => $org->id, 'X-Organization-Role' => 'teacher'];
        $studentHeaders = ['X-Organization-ID' => $org->id, 'X-Organization-Role' => 'student'];
        $this->actingAs($teacher)->withHeaders($teacherHeaders)->postJson('/api/exams/'.$exam->id.'/publish')->assertOk();
        $this->assertDatabaseMissing('lms_notifications', ['recipient_id' => $foreignGuardian->id, 'organization_id' => $org->id, 'event_key' => 'exam.published']);
        $attempt = ExamAttempt::create(['id' => (string) Str::ulid(), 'exam_id' => $exam->id, 'student_id' => $student->id, 'attempt_number' => 1, 'started_at' => now()->subMinute(), 'deadline_at' => now()->addMinutes(29), 'status' => 'in_progress', 'question_order' => [$question->id], 'option_order' => []]);
        ExamAnswer::create(['id' => (string) Str::ulid(), 'attempt_id' => $attempt->id, 'question_id' => $question->id, 'answer' => 'A', 'saved_at' => now()]);
        $this->actingAs($studentUser)->withHeaders($studentHeaders)->postJson('/api/exam-attempts/'.$attempt->id.'/submit')->assertOk()->assertJsonPath('status', 'graded');
        $this->assertDatabaseMissing('lms_notifications', ['recipient_id' => $foreignGuardian->id, 'organization_id' => $org->id, 'event_key' => 'exam.graded']);
        $this->assertDatabaseHas('exam_attempts', ['id' => $attempt->id, 'status' => 'graded', 'score' => '5.00']);
    }

    public function test_teacher_cannot_view_publish_or_grade_another_teachers_exam(): void
    {
        $org = $this->organization();
        $owner = $this->user('Exam owner');
        $other = $this->user('Other teacher');
        $studentUser = $this->user('Student');
        foreach ([$owner, $other] as $teacher) {
            OrganizationMembership::create(['id' => (string) Str::ulid(), 'organization_id' => $org->id, 'user_id' => $teacher->id, 'role_key' => 'teacher', 'permissions' => [], 'status' => 'active']);
        }
        $student = Student::create(['id' => (string) Str::ulid(), 'organization_id' => $org->id, 'user_id' => $studentUser->id, 'student_number' => 'EX-1', 'first_name' => 'Test', 'last_name' => 'Student', 'registration_status' => 'active']);
        $exam = Exam::create(['id' => (string) Str::ulid(), 'organization_id' => $org->id, 'created_by' => $owner->id, 'title' => 'Private exam', 'duration_seconds' => 3600, 'attempt_limit' => 1, 'published' => false, 'status' => 'draft']);
        $question = ExamQuestion::create(['id' => (string) Str::ulid(), 'exam_id' => $exam->id, 'type' => 'essay', 'prompt' => 'Explain', 'points' => 10, 'position' => 1]);
        $attempt = ExamAttempt::create(['id' => (string) Str::ulid(), 'exam_id' => $exam->id, 'student_id' => $student->id, 'attempt_number' => 1, 'started_at' => now()->subMinutes(10), 'deadline_at' => now()->addMinutes(50), 'status' => 'pending_grading', 'question_order' => [$question->id], 'option_order' => []]);
        ExamAnswer::create(['id' => (string) Str::ulid(), 'attempt_id' => $attempt->id, 'question_id' => $question->id, 'answer' => 'response', 'saved_at' => now()]);
        $headers = ['X-Organization-ID' => $org->id, 'X-Organization-Role' => 'teacher'];
        $this->actingAs($other)->withHeaders($headers)->getJson('/api/exams')->assertOk()->assertJsonMissing(['title' => 'Private exam']);
        $this->actingAs($other)->withHeaders($headers)->getJson('/api/exams/'.$exam->id.'/results')->assertForbidden();
        $this->actingAs($other)->withHeaders($headers)->postJson('/api/exams/'.$exam->id.'/publish')->assertForbidden();
        $this->actingAs($other)->withHeaders($headers)->postJson('/api/exam-attempts/'.$attempt->id.'/grade', ['answers' => [['question_id' => $question->id, 'points_awarded' => 10]]])->assertForbidden();
        $this->assertDatabaseHas('exams', ['id' => $exam->id, 'published' => false]);
        $this->assertDatabaseHas('exam_attempts', ['id' => $attempt->id, 'status' => 'pending_grading']);
    }
}
