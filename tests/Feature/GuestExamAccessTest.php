<?php

namespace Tests\Feature;

use App\Models\Exam;
use App\Models\ExamAttempt;
use App\Models\ExamQuestion;
use App\Models\Organization;
use App\Models\OrganizationMembership;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

class GuestExamAccessTest extends TestCase
{
    use RefreshDatabase;

    private function fixture(): array
    {
        $org = Organization::create(['id' => (string) Str::ulid(), 'name' => 'Guest exam school', 'slug' => 'guest-exam-'.Str::lower(Str::random(7)), 'type' => 'school', 'status' => 'active']);
        $teacher = User::create(['id' => (string) Str::ulid(), 'name' => 'Exam teacher', 'password' => 'long-test-password', 'status' => 'active', 'password_change_required' => false]);
        OrganizationMembership::create(['id' => (string) Str::ulid(), 'organization_id' => $org->id, 'user_id' => $teacher->id, 'role_key' => 'teacher', 'permissions' => [], 'status' => 'active']);
        $exam = Exam::create(['id' => (string) Str::ulid(), 'organization_id' => $org->id, 'created_by' => $teacher->id, 'title' => 'Guest chemistry', 'instructions' => 'Read each question carefully.', 'audience' => [], 'opens_at' => now()->subMinute(), 'closes_at' => now()->addHour(), 'duration_seconds' => 1800, 'attempt_limit' => 1, 'shuffle_questions' => false, 'shuffle_options' => false, 'published' => true, 'status' => 'published']);
        $question = ExamQuestion::create(['id' => (string) Str::ulid(), 'exam_id' => $exam->id, 'type' => 'single_choice', 'prompt' => 'Water formula?', 'options' => [['key' => 'A', 'text' => 'H2O'], ['key' => 'B', 'text' => 'CO2']], 'answer_key' => json_encode('A'), 'points' => 5, 'position' => 1]);
        $headers = ['X-Organization-ID' => $org->id, 'X-Organization-Role' => 'teacher'];

        return [$org, $teacher, $exam, $question, $headers];
    }

    private function enable(Exam $exam, array $headers, User $teacher): string
    {
        $response = $this->actingAs($teacher)->withHeaders($headers)->patchJson('/api/exams/'.$exam->id.'/guest-access', ['enabled' => true])->assertOk()->assertJsonPath('guest_access_enabled', true);
        $path = parse_url($response->json('share_url'), PHP_URL_PATH);

        return basename((string) $path);
    }

    public function test_guest_can_start_save_submit_and_appear_in_teacher_results_without_account(): void
    {
        [$org,$teacher,$exam,$question,$headers] = $this->fixture();
        $shareToken = $this->enable($exam, $headers, $teacher);
        $info = $this->getJson('/api/public/exams/'.$shareToken)->assertOk()->assertJsonPath('exam.title', 'Guest chemistry');
        $this->assertArrayNotHasKey('answer_key', $info->json('exam'));
        $started = $this->postJson('/api/public/exams/'.$shareToken.'/attempts', ['first_name' => 'سارا', 'last_name' => 'محمدی'])->assertCreated();
        $attemptId = $started->json('attempt_id');
        $secret = $started->json('guest_attempt_token');
        $this->assertNotEmpty($secret);
        $this->postJson('/api/public/exams/'.$shareToken.'/attempts', ['first_name' => ' سارا ', 'last_name' => 'محمدی'])->assertStatus(409);
        $this->assertSame(1, ExamAttempt::where('exam_id', $exam->id)->whereNull('student_id')->count());
        $this->assertDatabaseHas('exam_attempts', ['id' => $attemptId, 'student_id' => null, 'guest_first_name' => 'سارا', 'guest_last_name' => 'محمدی']);
        $this->assertArrayNotHasKey('answer_key', $started->json('questions.0'));
        $attemptHeaders = ['X-Exam-Attempt-Token' => $secret];
        $this->putJson('/api/public/exam-attempts/'.$attemptId.'/answers', ['question_id' => $question->id, 'answer' => 'B'], $attemptHeaders)->assertOk();
        $this->putJson('/api/public/exam-attempts/'.$attemptId.'/answers', ['question_id' => $question->id, 'answer' => 'A'], $attemptHeaders)->assertOk();
        $this->postJson('/api/public/exam-attempts/'.$attemptId.'/submit', [], $attemptHeaders)->assertOk()->assertJsonPath('status', 'graded')->assertJsonPath('score', '5.00');
        $this->getJson('/api/public/exam-attempts/'.$attemptId, $attemptHeaders)->assertOk()->assertJsonPath('score', '5.00');
        $results = $this->actingAs($teacher)->withHeaders($headers)->getJson('/api/exams/'.$exam->id.'/results')->assertOk()->assertJsonPath('attempts.data.0.guest_first_name', 'سارا')->assertJsonPath('attempts.data.0.guest_last_name', 'محمدی');
        $this->assertSame(1, ExamAttempt::where('exam_id', $exam->id)->whereNull('student_id')->count());
        $this->assertArrayNotHasKey('guest_attempt_token_hash', $results->json('attempts.data.0'));
    }

    public function test_guest_palette_review_and_resume_follow_independent_server_policies(): void
    {
        [$org,$teacher,$exam,$question,$headers] = $this->fixture();
        $exam->update(['allow_back_navigation' => false, 'allow_question_palette' => true, 'allow_review_before_submit' => true, 'allow_skip_unanswered' => true]);
        $second = ExamQuestion::create(['id' => (string) Str::ulid(), 'exam_id' => $exam->id, 'type' => 'single_choice', 'prompt' => 'Second question', 'options' => [['key' => 'A', 'text' => 'A'], ['key' => 'B', 'text' => 'B']], 'answer_key' => json_encode('A'), 'points' => 2, 'position' => 2]);
        $third = ExamQuestion::create(['id' => (string) Str::ulid(), 'exam_id' => $exam->id, 'type' => 'single_choice', 'prompt' => 'Third question', 'options' => [['key' => 'A', 'text' => 'A'], ['key' => 'B', 'text' => 'B']], 'answer_key' => json_encode('B'), 'points' => 2, 'position' => 3]);
        $shareToken = $this->enable($exam, $headers, $teacher);
        $started = $this->postJson('/api/public/exams/'.$shareToken.'/attempts', ['first_name' => 'Guest', 'last_name' => 'Learner'])->assertCreated();
        $id = $started->json('attempt_id');
        $token = $started->json('guest_attempt_token');
        $attemptHeaders = ['X-Exam-Attempt-Token' => $token];
        $this->postJson('/api/public/exam-attempts/'.$id.'/navigate', ['action' => 'jump', 'question_index' => 2], $attemptHeaders)->assertOk()->assertJsonPath('question_number', 3);
        $this->postJson('/api/public/exam-attempts/'.$id.'/navigate', ['action' => 'jump', 'question_index' => 0], $attemptHeaders)->assertOk()->assertJsonPath('question_number', 1);
        $this->postJson('/api/public/exam-attempts/'.$id.'/navigate', ['action' => 'previous'], $attemptHeaders)->assertForbidden();
        $this->postJson('/api/public/exam-attempts/'.$id.'/navigate', ['action' => 'review'], $attemptHeaders)->assertStatus(409);
        $this->postJson('/api/public/exam-attempts/'.$id.'/navigate', ['action' => 'jump', 'question_index' => 2], $attemptHeaders)->assertOk();
        $this->postJson('/api/public/exam-attempts/'.$id.'/navigate', ['action' => 'review'], $attemptHeaders)->assertOk()->assertJsonPath('navigation.review_mode', true);
        $this->postJson('/api/public/exam-attempts/'.$id.'/navigate', ['action' => 'jump', 'question_index' => 0], $attemptHeaders)->assertOk();
        $this->putJson('/api/public/exam-attempts/'.$id.'/answers', ['question_id' => $question->id, 'answer' => 'A'], $attemptHeaders)->assertStatus(409);
        $this->postJson('/api/public/exam-attempts/'.$id.'/navigate', ['action' => 'resume'], $attemptHeaders)->assertOk()->assertJsonPath('navigation.review_mode', false);
    }

    public function test_disabling_guest_access_revokes_in_progress_session_and_link(): void
    {
        [$org,$teacher,$exam,$question,$headers] = $this->fixture();
        $shareToken = $this->enable($exam, $headers, $teacher);
        $started = $this->postJson('/api/public/exams/'.$shareToken.'/attempts', ['first_name' => 'علی', 'last_name' => 'رضایی'])->assertCreated();
        $attemptId = $started->json('attempt_id');
        $secret = $started->json('guest_attempt_token');
        $this->actingAs($teacher)->withHeaders($headers)->patchJson('/api/exams/'.$exam->id.'/guest-access', ['enabled' => false])->assertOk()->assertJsonPath('guest_access_enabled', false)->assertJsonPath('cancelled_attempts', 1);
        $this->getJson('/api/public/exams/'.$shareToken)->assertNotFound();
        $this->putJson('/api/public/exam-attempts/'.$attemptId.'/answers', ['question_id' => $question->id, 'answer' => 'A'], ['X-Exam-Attempt-Token' => $secret])->assertNotFound();
        $this->assertDatabaseHas('exam_attempts', ['id' => $attemptId, 'status' => 'cancelled', 'guest_attempt_token_hash' => null]);
    }

    public function test_guest_navigation_is_token_scoped_and_follows_exam_policy(): void
    {
        [$org,$teacher,$exam,$question,$headers] = $this->fixture();
        $exam->update(['allow_back_navigation' => false, 'allow_question_palette' => false, 'allow_skip_unanswered' => true]);
        $second = ExamQuestion::create(['id' => (string) Str::ulid(), 'exam_id' => $exam->id, 'type' => 'single_choice', 'prompt' => 'Second question', 'options' => [['key' => 'A', 'text' => 'A'], ['key' => 'B', 'text' => 'B']], 'answer_key' => json_encode('B'), 'points' => 2, 'position' => 2]);
        $shareToken = $this->enable($exam, $headers, $teacher);
        $started = $this->postJson('/api/public/exams/'.$shareToken.'/attempts', ['first_name' => 'مینا', 'last_name' => 'آزاد'])->assertCreated()->assertJsonPath('question_number', 1);
        $id = $started->json('attempt_id');
        $token = $started->json('guest_attempt_token');
        $attemptHeaders = ['X-Exam-Attempt-Token' => $token];
        $this->putJson('/api/public/exam-attempts/'.$id.'/answers', ['question_id' => $second->id, 'answer' => 'B'], $attemptHeaders)->assertForbidden();
        $this->postJson('/api/public/exam-attempts/'.$id.'/navigate', ['action' => 'next'], $attemptHeaders)->assertOk()->assertJsonPath('question_number', 2);
        $this->putJson('/api/public/exam-attempts/'.$id.'/answers', ['question_id' => $second->id, 'answer' => 'B'], $attemptHeaders)->assertOk();
        $this->postJson('/api/public/exam-attempts/'.$id.'/navigate', ['action' => 'previous'], $attemptHeaders)->assertForbidden();
    }

    public function test_guest_links_cannot_start_or_show_new_attempts_when_the_organization_is_suspended(): void
    {
        [$org,$teacher,$exam,$question,$headers] = $this->fixture();
        $shareToken = $this->enable($exam, $headers, $teacher);
        $org->update(['status' => 'suspended']);

        $this->getJson('/api/public/exams/'.$shareToken)->assertNotFound();
        $this->postJson('/api/public/exams/'.$shareToken.'/attempts', ['first_name' => 'Guest', 'last_name' => 'Learner'])->assertNotFound();
    }
}
