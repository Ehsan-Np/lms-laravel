<?php

namespace Tests\Feature;

use App\Models\BotConnection;
use App\Models\Exam;
use App\Models\ExamAttempt;
use App\Models\ExamQuestion;
use App\Models\Family;
use App\Models\FamilyGuardian;
use App\Models\Organization;
use App\Models\OrganizationMembership;
use App\Models\Student;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Str;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Tests\TestCase;

class ExamNavigationAndSpreadsheetImportTest extends TestCase
{
    use RefreshDatabase;

    private function fixture(): array
    {
        $org = Organization::create(['id' => (string) Str::ulid(), 'name' => 'Exam controls', 'slug' => 'exam-controls-'.Str::lower(Str::random(7)), 'type' => 'school', 'status' => 'active']);
        $teacher = $this->user('Question designer');
        $studentUser = $this->user('Learner');
        foreach ([[$teacher, 'teacher'], [$studentUser, 'student']] as [$user,$role]) {
            OrganizationMembership::create(['id' => (string) Str::ulid(), 'organization_id' => $org->id, 'user_id' => $user->id, 'role_key' => $role, 'permissions' => [], 'status' => 'active']);
        }
        $student = Student::create(['id' => (string) Str::ulid(), 'organization_id' => $org->id, 'user_id' => $studentUser->id, 'student_number' => 'NAV-1', 'first_name' => 'Learner', 'last_name' => 'One', 'grade' => 'grade-8', 'registration_status' => 'active']);
        $headers = ['X-Organization-ID' => $org->id, 'X-Organization-Role' => 'student'];

        return [$org, $teacher, $studentUser, $student, $headers];
    }

    private function user(string $name): User
    {
        return User::create(['id' => (string) Str::ulid(), 'name' => $name, 'password' => 'long-test-password', 'status' => 'active', 'password_change_required' => false]);
    }

    public function test_navigation_policies_are_enforced_on_server_and_only_current_question_is_sent(): void
    {
        [$org,$teacher,$studentUser,$student,$headers] = $this->fixture();
        $exam = Exam::create(['id' => (string) Str::ulid(), 'organization_id' => $org->id, 'created_by' => $teacher->id, 'title' => 'Controlled exam', 'audience' => [], 'duration_seconds' => 3600, 'attempt_limit' => 1, 'shuffle_questions' => false, 'shuffle_options' => false, 'allow_back_navigation' => false, 'allow_question_palette' => false, 'allow_review_before_submit' => false, 'allow_skip_unanswered' => false, 'allow_answer_change' => false, 'published' => true, 'status' => 'published']);
        $questions = [];
        foreach (['A', 'B', 'A'] as $index => $correct) {
            $questions[] = ExamQuestion::create(['id' => (string) Str::ulid(), 'exam_id' => $exam->id, 'type' => 'single_choice', 'prompt' => 'Question '.($index + 1), 'options' => [['key' => 'A', 'text' => 'Choice A'], ['key' => 'B', 'text' => 'Choice B']], 'answer_key' => json_encode($correct), 'points' => 1, 'position' => $index + 1]);
        }
        $started = $this->actingAs($studentUser)->withHeaders($headers)->postJson('/api/exams/'.$exam->id.'/attempts')->assertOk()->assertJsonPath('question_number', 1)->assertJsonPath('total_questions', 3)->assertJsonPath('navigation.allow_back', false)->assertJsonPath('navigation.allow_palette', false)->assertJsonCount(1, 'questions');
        $this->assertArrayNotHasKey('answer_key', $started->json('questions.0'));
        $attemptId = $started->json('attempt_id');
        $q1 = $questions[0];
        $q2 = $questions[1];
        $q3 = $questions[2];
        $this->actingAs($studentUser)->withHeaders($headers)->postJson('/api/exam-attempts/'.$attemptId.'/navigate', ['action' => 'next'])->assertUnprocessable();
        $this->actingAs($studentUser)->withHeaders($headers)->putJson('/api/exam-attempts/'.$attemptId.'/answers', ['question_id' => $q2->id, 'answer' => 'A'])->assertForbidden();
        $this->actingAs($studentUser)->withHeaders($headers)->putJson('/api/exam-attempts/'.$attemptId.'/answers', ['question_id' => $q1->id, 'answer' => 'A'])->assertOk();
        $next = $this->actingAs($studentUser)->withHeaders($headers)->postJson('/api/exam-attempts/'.$attemptId.'/navigate', ['action' => 'next'])->assertOk()->assertJsonPath('question_number', 2);
        $this->actingAs($studentUser)->withHeaders($headers)->postJson('/api/exam-attempts/'.$attemptId.'/navigate', ['action' => 'previous'])->assertForbidden();
        $this->actingAs($studentUser)->withHeaders($headers)->postJson('/api/exam-attempts/'.$attemptId.'/navigate', ['action' => 'jump', 'question_index' => 0])->assertForbidden();
        $this->actingAs($studentUser)->withHeaders($headers)->putJson('/api/exam-attempts/'.$attemptId.'/answers', ['question_id' => $q2->id, 'answer' => 'B'])->assertOk();
        $this->actingAs($studentUser)->withHeaders($headers)->putJson('/api/exam-attempts/'.$attemptId.'/answers', ['question_id' => $q2->id, 'answer' => 'A'])->assertStatus(409);
        $this->actingAs($studentUser)->withHeaders($headers)->postJson('/api/exam-attempts/'.$attemptId.'/navigate', ['action' => 'next'])->assertOk()->assertJsonPath('question_number', 3);
        $this->actingAs($studentUser)->withHeaders($headers)->postJson('/api/exam-attempts/'.$attemptId.'/submit', [])->assertUnprocessable();
        $this->actingAs($studentUser)->withHeaders($headers)->putJson('/api/exam-attempts/'.$attemptId.'/answers', ['question_id' => $q3->id, 'answer' => 'A'])->assertOk();
        $this->actingAs($studentUser)->withHeaders($headers)->postJson('/api/exam-attempts/'.$attemptId.'/submit', [])->assertOk()->assertJsonPath('status', 'graded');
        $this->assertDatabaseHas('exam_attempts', ['id' => $attemptId, 'current_question_index' => 2]);
    }

    public function test_question_palette_jump_is_independent_from_previous_button_policy(): void
    {
        [$org,$teacher,$studentUser,$student,$headers] = $this->fixture();
        $exam = Exam::create(['id' => (string) Str::ulid(), 'organization_id' => $org->id, 'created_by' => $teacher->id, 'title' => 'Independent controls', 'audience' => [], 'duration_seconds' => 3600, 'attempt_limit' => 1, 'shuffle_questions' => false, 'shuffle_options' => false, 'allow_back_navigation' => false, 'allow_question_palette' => true, 'allow_review_before_submit' => false, 'allow_skip_unanswered' => true, 'allow_answer_change' => true, 'published' => true, 'status' => 'published']);
        foreach (['One', 'Two', 'Three'] as $index => $title) {
            ExamQuestion::create(['id' => (string) Str::ulid(), 'exam_id' => $exam->id, 'type' => 'single_choice', 'prompt' => $title, 'options' => [['key' => 'A', 'text' => 'A'], ['key' => 'B', 'text' => 'B']], 'answer_key' => json_encode('A'), 'points' => 1, 'position' => $index + 1]);
        }
        $started = $this->actingAs($studentUser)->withHeaders($headers)->postJson('/api/exams/'.$exam->id.'/attempts')->assertOk()->assertJsonPath('navigation.allow_back', false)->assertJsonPath('navigation.allow_palette', true);
        $id = $started->json('attempt_id');
        $this->actingAs($studentUser)->withHeaders($headers)->postJson('/api/exam-attempts/'.$id.'/navigate', ['action' => 'jump', 'question_index' => 2])->assertOk()->assertJsonPath('question_number', 3);
        $this->actingAs($studentUser)->withHeaders($headers)->postJson('/api/exam-attempts/'.$id.'/navigate', ['action' => 'jump', 'question_index' => 0])->assertOk()->assertJsonPath('question_number', 1);
        $this->actingAs($studentUser)->withHeaders($headers)->postJson('/api/exam-attempts/'.$id.'/navigate', ['action' => 'previous'])->assertForbidden();
    }

    public function test_final_review_is_explicit_and_resume_restores_regular_navigation_policy(): void
    {
        [$org,$teacher,$studentUser,$student,$headers] = $this->fixture();
        $exam = Exam::create(['id' => (string) Str::ulid(), 'organization_id' => $org->id, 'created_by' => $teacher->id, 'title' => 'Review controls', 'audience' => [], 'duration_seconds' => 3600, 'attempt_limit' => 1, 'shuffle_questions' => false, 'shuffle_options' => false, 'allow_back_navigation' => false, 'allow_question_palette' => true, 'allow_review_before_submit' => true, 'allow_skip_unanswered' => false, 'allow_answer_change' => true, 'published' => true, 'status' => 'published']);
        foreach (['One', 'Two', 'Three'] as $index => $title) {
            ExamQuestion::create(['id' => (string) Str::ulid(), 'exam_id' => $exam->id, 'type' => 'short_answer', 'prompt' => $title, 'options' => [], 'answer_key' => json_encode('done'), 'points' => 1, 'position' => $index + 1]);
        }
        $started = $this->actingAs($studentUser)->withHeaders($headers)->postJson('/api/exams/'.$exam->id.'/attempts')->assertOk();
        $id = $started->json('attempt_id');
        $this->actingAs($studentUser)->withHeaders($headers)->postJson('/api/exam-attempts/'.$id.'/navigate', ['action' => 'review'])->assertStatus(409);
        $q1 = ExamQuestion::where('exam_id', $exam->id)->where('position', 1)->firstOrFail();
        $q2 = ExamQuestion::where('exam_id', $exam->id)->where('position', 2)->firstOrFail();
        $this->actingAs($studentUser)->withHeaders($headers)->putJson('/api/exam-attempts/'.$id.'/answers', ['question_id' => $q1->id, 'answer' => 'done'])->assertOk();
        $this->actingAs($studentUser)->withHeaders($headers)->postJson('/api/exam-attempts/'.$id.'/navigate', ['action' => 'next'])->assertOk()->assertJsonPath('question_number', 2);
        $this->actingAs($studentUser)->withHeaders($headers)->putJson('/api/exam-attempts/'.$id.'/answers', ['question_id' => $q2->id, 'answer' => 'done'])->assertOk();
        $this->actingAs($studentUser)->withHeaders($headers)->postJson('/api/exam-attempts/'.$id.'/navigate', ['action' => 'next'])->assertOk()->assertJsonPath('question_number', 3);
        $this->actingAs($studentUser)->withHeaders($headers)->postJson('/api/exam-attempts/'.$id.'/navigate', ['action' => 'review'])->assertOk()->assertJsonPath('question_number', 3)->assertJsonPath('navigation.review_mode', true);
        $this->actingAs($studentUser)->withHeaders($headers)->postJson('/api/exam-attempts/'.$id.'/navigate', ['action' => 'jump', 'question_index' => 0])->assertOk()->assertJsonPath('question_number', 1);
        $this->actingAs($studentUser)->withHeaders($headers)->putJson('/api/exam-attempts/'.$id.'/answers', ['question_id' => $q1->id, 'answer' => ''])->assertStatus(409);
        $this->actingAs($studentUser)->withHeaders($headers)->postJson('/api/exam-attempts/'.$id.'/navigate', ['action' => 'jump', 'question_index' => 2])->assertOk()->assertJsonPath('question_number', 3);
        $this->actingAs($studentUser)->withHeaders($headers)->postJson('/api/exam-attempts/'.$id.'/navigate', ['action' => 'resume'])->assertOk()->assertJsonPath('navigation.review_mode', false);
        $this->actingAs($studentUser)->withHeaders($headers)->postJson('/api/exam-attempts/'.$id.'/navigate', ['action' => 'jump', 'question_index' => 0])->assertOk()->assertJsonPath('question_number', 1);
        $this->actingAs($studentUser)->withHeaders($headers)->putJson('/api/exam-attempts/'.$id.'/answers', ['question_id' => $q1->id, 'answer' => ''])->assertOk();
        $this->actingAs($studentUser)->withHeaders($headers)->postJson('/api/exam-attempts/'.$id.'/navigate', ['action' => 'jump', 'question_index' => 2])->assertUnprocessable();
    }

    public function test_student_attempt_history_is_tenant_scoped_and_attempt_results_are_owner_only(): void
    {
        [$org,$teacher,$studentUser,$student,$headers] = $this->fixture();
        $exam = Exam::create(['id' => (string) Str::ulid(), 'organization_id' => $org->id, 'created_by' => $teacher->id, 'title' => 'Private result', 'audience' => [], 'duration_seconds' => 900, 'attempt_limit' => 2, 'shuffle_questions' => false, 'shuffle_options' => false, 'published' => true, 'status' => 'published', 'show_correct_answers_after_submit' => false]);
        $own = ExamAttempt::create(['id' => (string) Str::ulid(), 'exam_id' => $exam->id, 'student_id' => $student->id, 'attempt_number' => 1, 'started_at' => now()->subMinutes(10), 'deadline_at' => now()->subMinutes(5), 'submitted_at' => now()->subMinutes(5), 'status' => 'graded', 'score' => 8, 'question_order' => [], 'option_order' => []]);

        $history = $this->actingAs($studentUser)->withHeaders($headers)->getJson('/api/my/exam-attempts')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $own->id)->assertJsonPath('data.0.exam_title', 'Private result')->assertJsonPath('data.0.score', '8.00')->assertJsonPath('data.0.result_available', false);
        $this->assertArrayNotHasKey('student_id', $history->json('data.0'));

        $otherUser = $this->user('Other learner');
        OrganizationMembership::create(['id' => (string) Str::ulid(), 'organization_id' => $org->id, 'user_id' => $otherUser->id, 'role_key' => 'student', 'permissions' => [], 'status' => 'active']);
        $otherStudent = Student::create(['id' => (string) Str::ulid(), 'organization_id' => $org->id, 'user_id' => $otherUser->id, 'student_number' => 'NAV-2', 'first_name' => 'Other', 'last_name' => 'Learner', 'grade' => 'grade-8', 'registration_status' => 'active']);
        ExamAttempt::create(['id' => (string) Str::ulid(), 'exam_id' => $exam->id, 'student_id' => $otherStudent->id, 'attempt_number' => 1, 'started_at' => now(), 'deadline_at' => now()->addMinutes(15), 'status' => 'in_progress', 'question_order' => [], 'option_order' => []]);

        $this->actingAs($studentUser)->withHeaders($headers)->getJson('/api/exam-attempts/'.$own->id)->assertOk()->assertJsonPath('attempt.id', $own->id);
        $this->actingAs($otherUser)->withHeaders($headers)->getJson('/api/exam-attempts/'.$own->id)->assertNotFound();
        $this->actingAs($studentUser)->withHeaders($headers)->getJson('/api/my/exam-attempts')->assertOk()->assertJsonCount(1, 'data');
    }

    public function test_guardian_can_review_only_attempts_of_active_children_in_approved_family(): void
    {
        [$org,$teacher,$studentUser,$student] = $this->fixture();
        $guardian = $this->user('Guardian account');
        OrganizationMembership::create(['id' => (string) Str::ulid(), 'organization_id' => $org->id, 'user_id' => $guardian->id, 'role_key' => 'guardian', 'permissions' => [], 'status' => 'active']);
        $family = Family::create(['id' => (string) Str::ulid(), 'title' => 'Approved family', 'created_by' => $guardian->id, 'organization_id' => $org->id, 'registration_status' => 'approved']);
        FamilyGuardian::create(['id' => (string) Str::ulid(), 'family_id' => $family->id, 'user_id' => $guardian->id, 'name' => 'Guardian', 'relationship' => 'parent', 'is_primary' => true, 'is_deceased' => false, 'verification_status' => 'otp_verified']);
        $student->update(['family_id' => $family->id]);
        BotConnection::create(['id' => (string) Str::ulid(), 'organization_id' => $org->id, 'user_id' => $guardian->id, 'platform' => 'telegram', 'external_chat_id' => 'guardian-chat', 'status' => 'active', 'connected_at' => now()]);
        $exam = Exam::create(['id' => (string) Str::ulid(), 'organization_id' => $org->id, 'created_by' => $teacher->id, 'title' => 'Child exam', 'audience' => [], 'duration_seconds' => 900, 'attempt_limit' => 1, 'shuffle_questions' => false, 'shuffle_options' => false, 'published' => true, 'status' => 'published', 'show_correct_answers_after_submit' => false]);
        $childAttempt = ExamAttempt::create(['id' => (string) Str::ulid(), 'exam_id' => $exam->id, 'student_id' => $student->id, 'attempt_number' => 1, 'started_at' => now()->subMinutes(5), 'deadline_at' => now()->addMinutes(10), 'status' => 'in_progress', 'question_order' => [], 'option_order' => []]);
        $otherUser = $this->user('Unrelated learner');
        $otherStudent = Student::create(['id' => (string) Str::ulid(), 'organization_id' => $org->id, 'user_id' => $otherUser->id, 'student_number' => 'NAV-UNRELATED', 'first_name' => 'Unrelated', 'last_name' => 'Learner', 'grade' => 'grade-8', 'registration_status' => 'active']);
        $unrelatedAttempt = ExamAttempt::create(['id' => (string) Str::ulid(), 'exam_id' => $exam->id, 'student_id' => $otherStudent->id, 'attempt_number' => 1, 'started_at' => now(), 'deadline_at' => now()->addMinutes(10), 'status' => 'in_progress', 'question_order' => [], 'option_order' => []]);
        $guardianHeaders = ['X-Organization-ID' => $org->id, 'X-Organization-Role' => 'guardian'];

        $this->actingAs($guardian)->withHeaders($guardianHeaders)->getJson('/api/my/guardian-exam-attempts')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $childAttempt->id)->assertJsonPath('data.0.student_name', 'Learner One');
        $this->actingAs($guardian)->withHeaders($guardianHeaders)->getJson('/api/exam-attempts/'.$childAttempt->id)->assertOk()->assertJsonPath('attempt.id', $childAttempt->id);
        $this->actingAs($guardian)->withHeaders($guardianHeaders)->getJson('/api/exam-attempts/'.$unrelatedAttempt->id)->assertNotFound();
    }

    public function test_teacher_can_edit_only_an_unattempted_owned_draft_exam(): void
    {
        [$org,$teacher,$studentUser,$student] = $this->fixture();
        $exam = Exam::create(['id' => (string) Str::ulid(), 'organization_id' => $org->id, 'created_by' => $teacher->id, 'title' => 'Draft exam', 'audience' => [], 'duration_seconds' => 900, 'attempt_limit' => 1, 'shuffle_questions' => false, 'shuffle_options' => false, 'allow_back_navigation' => true, 'allow_question_palette' => true, 'allow_review_before_submit' => true, 'allow_skip_unanswered' => true, 'allow_answer_change' => true, 'show_correct_answers_after_submit' => false, 'published' => false, 'status' => 'draft']);
        ExamQuestion::create(['id' => (string) Str::ulid(), 'exam_id' => $exam->id, 'type' => 'single_choice', 'prompt' => 'Old prompt', 'options' => [['key' => 'A', 'text' => 'Old A'], ['key' => 'B', 'text' => 'Old B']], 'answer_key' => json_encode('A'), 'points' => 1, 'position' => 1]);
        $headers = ['X-Organization-ID' => $org->id, 'X-Organization-Role' => 'teacher'];
        $this->actingAs($teacher)->withHeaders($headers)->getJson('/api/exams/'.$exam->id)->assertOk()->assertJsonPath('questions.0.answer_key', 'A');
        $payload = ['title' => 'Updated draft', 'instructions' => 'Updated instructions', 'audience' => ['grade-8'], 'opens_at' => null, 'closes_at' => null, 'duration_seconds' => 1800, 'attempt_limit' => 2, 'shuffle_questions' => true, 'shuffle_options' => false, 'allow_back_navigation' => false, 'allow_question_palette' => true, 'allow_review_before_submit' => true, 'allow_skip_unanswered' => false, 'allow_answer_change' => false, 'show_correct_answers_after_submit' => true, 'questions' => [['type' => 'single_choice', 'prompt' => 'New prompt', 'points' => 3, 'options' => [['key' => 'A', 'text' => 'Choice A'], ['key' => 'B', 'text' => 'Choice B']], 'answer_key' => 'B', 'metadata' => ['explanation' => 'Reason', 'difficulty' => 'medium']]]];
        $this->actingAs($teacher)->withHeaders($headers)->patchJson('/api/exams/'.$exam->id, $payload)->assertOk()->assertJsonPath('exam.title', 'Updated draft');
        $this->assertDatabaseHas('exams', ['id' => $exam->id, 'title' => 'Updated draft', 'duration_seconds' => 1800, 'published' => false]);
        $this->assertDatabaseMissing('exam_questions', ['exam_id' => $exam->id, 'prompt' => 'Old prompt']);
        $updatedQuestion = ExamQuestion::where('exam_id', $exam->id)->firstOrFail();
        $this->assertSame('New prompt', $updatedQuestion->prompt);
        $this->assertSame('"B"', $updatedQuestion->answer_key);

        ExamAttempt::create(['id' => (string) Str::ulid(), 'exam_id' => $exam->id, 'student_id' => $student->id, 'attempt_number' => 1, 'started_at' => now(), 'deadline_at' => now()->addMinutes(30), 'status' => 'in_progress', 'question_order' => [$updatedQuestion->id], 'option_order' => []]);
        $this->actingAs($teacher)->withHeaders($headers)->patchJson('/api/exams/'.$exam->id, $payload)->assertStatus(409);
        $otherTeacher = $this->user('Another teacher');
        OrganizationMembership::create(['id' => (string) Str::ulid(), 'organization_id' => $org->id, 'user_id' => $otherTeacher->id, 'role_key' => 'teacher', 'permissions' => [], 'status' => 'active']);
        $otherHeaders = ['X-Organization-ID' => $org->id, 'X-Organization-Role' => 'teacher'];
        $this->actingAs($otherTeacher)->withHeaders($otherHeaders)->getJson('/api/exams/'.$exam->id)->assertForbidden();
    }

    public function test_xlsx_import_creates_a_draft_and_never_evaluates_spreadsheet_formulas(): void
    {
        [$org,$teacher,$studentUser,$student] = $this->fixture();
        $file = $this->makeWorkbook(false);
        $this->actingAs($teacher)->withHeaders(['X-Organization-ID' => $org->id, 'X-Organization-Role' => 'teacher', 'Accept' => 'application/json'])->post('/api/exams/import/preview', ['file' => $file])->assertOk()->assertJsonPath('validated', true)->assertJsonPath('questions.0.answer_key', 'B');
        $created = $this->actingAs($teacher)->withHeaders(['X-Organization-ID' => $org->id, 'X-Organization-Role' => 'teacher', 'Accept' => 'application/json'])->post('/api/exams/import', ['file' => $file])->assertCreated()->assertJsonPath('imported_questions', 1)->assertJsonPath('exam.title', 'Imported algebra')->assertJsonPath('exam.published', false)->assertJsonPath('exam.allow_back_navigation', false);
        $question = ExamQuestion::where('exam_id', $created->json('exam.id'))->firstOrFail();
        $this->assertSame('\\(x^2+1\\) را محاسبه کنید.', $question->prompt);
        $this->assertSame('B', json_decode($question->answer_key, true));
        $orderingFile = $this->makeWorkbook(false, 'ordering');
        $this->actingAs($teacher)->withHeaders(['X-Organization-ID' => $org->id, 'X-Organization-Role' => 'teacher', 'Accept' => 'application/json'])->post('/api/exams/import/preview', ['file' => $orderingFile])->assertOk()->assertJsonPath('questions.0.type', 'ordering')->assertJsonPath('questions.0.answer_key.0', 'B')->assertJsonPath('questions.0.answer_key.1', 'A');
        $badFile = $this->makeWorkbook(true);
        $this->actingAs($teacher)->withHeaders(['X-Organization-ID' => $org->id, 'X-Organization-Role' => 'teacher', 'Accept' => 'application/json'])->post('/api/exams/import', ['file' => $badFile])->assertUnprocessable();
    }

    private function makeWorkbook(bool $formula, string $type = 'single_choice'): UploadedFile
    {
        $book = new Spreadsheet;
        $settings = $book->getActiveSheet();
        $settings->setTitle('Settings');
        $values = ['title' => 'Imported algebra', 'instructions' => 'Use the formula notation shown in the question.', 'duration_minutes' => 30, 'attempt_limit' => 2, 'opens_at' => '', 'closes_at' => '', 'audience' => 'grade-8', 'shuffle_questions' => 'FALSE', 'shuffle_options' => 'FALSE', 'allow_back_navigation' => 'FALSE', 'allow_question_palette' => 'TRUE', 'allow_review_before_submit' => 'TRUE', 'allow_skip_unanswered' => 'FALSE', 'allow_answer_change' => 'TRUE', 'show_correct_answers_after_submit' => 'TRUE'];
        $row = 2;
        foreach ($values as $key => $value) {
            $settings->setCellValue("A{$row}", $key);
            $settings->setCellValue("B{$row}", $value);
            $row++;
        }
        $questions = $book->createSheet();
        $questions->setTitle('Questions');
        $headers = ['question_no', 'type', 'prompt', 'points', 'option_a', 'option_b', 'option_c', 'option_d', 'option_e', 'option_f', 'option_g', 'option_h', 'option_i', 'option_j', 'answer_key', 'explanation', 'difficulty'];
        foreach ($headers as $i => $header) {
            $questions->setCellValue([$i + 1, 1], $header);
        }
        $questions->setCellValue('A2', 1);
        $questions->setCellValue('B2', $type);
        if ($formula) {
            $questions->setCellValue('C2', '=1+1');
        } else {
            $questions->setCellValueExplicit('C2', '\\(x^2+1\\) را محاسبه کنید.', DataType::TYPE_STRING);
        }$questions->setCellValue('D2', 2);
        $questions->setCellValue('E2', '۲');
        $questions->setCellValue('F2', '۳');
        $questions->setCellValue('O2', $type === 'ordering' ? 'B,A' : 'B');
        $questions->setCellValue('P2', 'توضیح نمونه');
        $questions->setCellValue('Q2', 'medium');
        $path = tempnam(sys_get_temp_dir(), 'exam-import-').'.xlsx';
        (new Xlsx($book))->save($path);
        $book->disconnectWorksheets();

        return new UploadedFile($path, 'exam.xlsx', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', null, true);
    }
}
