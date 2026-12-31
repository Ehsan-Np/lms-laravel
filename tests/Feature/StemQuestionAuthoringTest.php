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
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;

class StemQuestionAuthoringTest extends TestCase
{
    use RefreshDatabase;

    public function test_teacher_can_create_exam_with_book_alignment_figures_and_an_autograded_numeric_question(): void
    {
        $org = Organization::create([
            'id' => (string) Str::ulid(), 'name' => 'STEM School',
            'slug' => 'stem-'.Str::lower(Str::random(8)), 'type' => 'school', 'status' => 'active',
        ]);
        $teacher = $this->user('STEM Teacher');
        OrganizationMembership::create([
            'id' => (string) Str::ulid(), 'organization_id' => $org->id, 'user_id' => $teacher->id,
            'role_key' => 'teacher', 'permissions' => [], 'status' => 'active',
        ]);
        $headers = ['X-Organization-ID' => $org->id, 'X-Organization-Role' => 'teacher'];
        $figure = [
            'id' => 'atom-na', 'type' => 'chem_atom', 'title' => 'ساختار اتم سدیم',
            'caption' => 'آرایش الکترونی را بررسی کنید.',
            'data' => ['symbol' => 'Na', 'protons' => 11, 'neutrons' => 12, 'shells' => '2,8,1', 'charge' => ''],
        ];
        $created = $this->actingAs($teacher)->withHeaders($headers)->postJson('/api/exams', [
            'title' => 'آزمون شیمی و اندازه‌گیری', 'instructions' => 'واحد را در پاسخ بنویسید.',
            'subject_area' => 'شیمی', 'grade_level' => 'پایه دهم', 'academic_track' => 'علوم تجربی',
            'book_code' => '110210', 'school_year' => '۱۴۰۵–۱۴۰۶', 'audience' => [],
            'duration_seconds' => 600, 'attempt_limit' => 1, 'shuffle_questions' => false, 'shuffle_options' => false,
            'questions' => [[
                'type' => 'numeric', 'prompt' => 'جرم نمونه برابر \\(2.5\\) است. پاسخ را با واحد بنویسید.',
                'points' => 4, 'answer_key' => ['value' => 2.5, 'tolerance' => 0.05, 'accepted_units' => ['g', 'گرم']],
                'metadata' => ['difficulty' => 'medium', 'chapter' => 'اندازه‌گیری', 'topic' => 'جرم و یکا', 'figures' => [$figure]],
            ]],
        ])->assertCreated()
            ->assertJsonPath('exam.subject_area', 'شیمی')
            ->assertJsonPath('exam.book_code', '110210')
            ->assertJsonPath('exam.questions.0.metadata.figures.0.data.shells', '2,8,1');

        $studentUser = $this->user('STEM Learner');
        OrganizationMembership::create([
            'id' => (string) Str::ulid(), 'organization_id' => $org->id, 'user_id' => $studentUser->id,
            'role_key' => 'student', 'permissions' => [], 'status' => 'active',
        ]);
        $student = Student::create([
            'id' => (string) Str::ulid(), 'organization_id' => $org->id, 'user_id' => $studentUser->id,
            'student_number' => 'STEM-1', 'first_name' => 'Learner', 'last_name' => 'One',
            'grade' => 'grade-10', 'registration_status' => 'active',
        ]);
        $examId = $created->json('exam.id');
        $this->actingAs($teacher)->withHeaders($headers)->postJson('/api/exams/'.$examId.'/publish')->assertOk();
        $studentHeaders = ['X-Organization-ID' => $org->id, 'X-Organization-Role' => 'student'];
        $attempt = $this->actingAs($studentUser)->withHeaders($studentHeaders)
            ->postJson('/api/exams/'.$examId.'/attempts')->assertOk()
            ->assertJsonPath('questions.0.figures.0.type', 'chem_atom')
            ->assertJsonMissingPath('questions.0.answer_key');
        $attemptId = $attempt->json('attempt_id');
        $questionId = $attempt->json('questions.0.id');
        $this->actingAs($studentUser)->withHeaders($studentHeaders)
            ->putJson('/api/exam-attempts/'.$attemptId.'/answers', [
                'question_id' => $questionId, 'answer' => '۲٫۵ گرم',
            ])->assertOk();
        $this->actingAs($studentUser)->withHeaders($studentHeaders)
            ->postJson('/api/exam-attempts/'.$attemptId.'/submit')
            ->assertOk()->assertJsonPath('status', 'graded')->assertJsonPath('score', '4.00');
        $this->assertDatabaseHas('students', ['id' => $student->id, 'organization_id' => $org->id]);
    }

    public function test_numeric_question_rejects_answers_with_an_unapproved_unit(): void
    {
        $org = Organization::create([
            'id' => (string) Str::ulid(), 'name' => 'Unit School',
            'slug' => 'unit-'.Str::lower(Str::random(8)), 'type' => 'school', 'status' => 'active',
        ]);
        $teacher = $this->user('Teacher');
        $studentUser = $this->user('Learner');
        OrganizationMembership::create(['id' => (string) Str::ulid(), 'organization_id' => $org->id, 'user_id' => $studentUser->id, 'role_key' => 'student', 'permissions' => [], 'status' => 'active']);
        $student = Student::create(['id' => (string) Str::ulid(), 'organization_id' => $org->id, 'user_id' => $studentUser->id, 'student_number' => 'UNIT-1', 'first_name' => 'Learner', 'last_name' => 'Two', 'grade' => 'grade-10', 'registration_status' => 'active']);
        $exam = Exam::create(['id' => (string) Str::ulid(), 'organization_id' => $org->id, 'created_by' => $teacher->id, 'title' => 'Units', 'audience' => [], 'duration_seconds' => 600, 'attempt_limit' => 1, 'shuffle_questions' => false, 'shuffle_options' => false, 'published' => true, 'status' => 'published']);
        $question = ExamQuestion::create(['id' => (string) Str::ulid(), 'exam_id' => $exam->id, 'type' => 'numeric', 'prompt' => 'Value?', 'options' => null, 'answer_key' => json_encode(['value' => 2.5, 'tolerance' => 0.1, 'accepted_units' => ['m', 'meter']], JSON_UNESCAPED_UNICODE), 'points' => 1, 'position' => 1]);
        $headers = ['X-Organization-ID' => $org->id, 'X-Organization-Role' => 'student'];
        $attempt = $this->actingAs($studentUser)->withHeaders($headers)->postJson('/api/exams/'.$exam->id.'/attempts')->assertOk();
        $this->actingAs($studentUser)->withHeaders($headers)->putJson('/api/exam-attempts/'.$attempt->json('attempt_id').'/answers', ['question_id' => $question->id, 'answer' => '2.5 cm'])->assertOk();
        $this->actingAs($studentUser)->withHeaders($headers)->postJson('/api/exam-attempts/'.$attempt->json('attempt_id').'/submit')->assertOk()->assertJsonPath('status', 'graded')->assertJsonPath('score', '0.00');
        $this->assertSame($student->id, ExamAttempt::where('exam_id', $exam->id)->firstOrFail()->student_id);
    }

    public function test_teacher_can_upload_private_question_image_and_use_it_with_a_general_diagram(): void
    {
        Storage::fake('private');
        $org = Organization::create(['id' => (string) Str::ulid(), 'name' => 'Arts and Languages School', 'slug' => 'media-'.Str::lower(Str::random(8)), 'type' => 'school', 'status' => 'active']);
        $teacher = $this->user('Question author');
        OrganizationMembership::create(['id' => (string) Str::ulid(), 'organization_id' => $org->id, 'user_id' => $teacher->id, 'role_key' => 'teacher', 'permissions' => [], 'status' => 'active']);
        $headers = ['X-Organization-ID' => $org->id, 'X-Organization-Role' => 'teacher'];
        $upload = $this->actingAs($teacher)->withHeaders($headers)->postJson('/api/exams/assets', [
            'file' => $this->tinyPng(), 'alt' => 'A historical map with three marked regions',
        ])->assertCreated()->assertJsonPath('mime_type', 'image/png')->assertJsonMissingPath('storage_path')->assertJsonMissingPath('sha256');
        $assetId = $upload->json('asset_id');
        $diagram = ['id' => 'canvas-1', 'type' => 'diagram', 'title' => 'Timeline', 'data' => ['elements' => [
            ['id' => 'line-1', 'type' => 'arrow', 'x' => 40, 'y' => 100, 'w' => 420, 'h' => 0, 'label' => 'From origin to outcome', 'color' => '#5e50b5', 'fill' => 'none'],
            ['id' => 'text-1', 'type' => 'text', 'x' => 200, 'y' => 60, 'w' => 20, 'h' => 20, 'label' => '1890', 'color' => '#c85373', 'fill' => 'none'],
        ]]];
        $image = ['id' => 'image-1', 'type' => 'image', 'title' => 'Map source', 'data' => ['asset_id' => $assetId, 'alt' => 'Annotated historical map']];
        $created = $this->actingAs($teacher)->withHeaders($headers)->postJson('/api/exams', [
            'title' => 'History source analysis', 'subject_area' => 'History', 'grade_level' => 'Grade 8', 'academic_track' => 'General', 'book_code' => 'history-8', 'school_year' => '2026-2027',
            'duration_seconds' => 600, 'questions' => [['type' => 'essay', 'prompt' => 'Analyze the map and place events on the timeline.', 'points' => 5, 'answer_key' => null, 'metadata' => ['figures' => [$image, $diagram]]]],
        ])->assertCreated();
        $examId = $created->json('exam.id');
        $this->assertDatabaseHas('exam_question_assets', ['id' => $assetId, 'organization_id' => $org->id, 'exam_id' => $examId]);
        $this->actingAs($teacher)->withHeaders($headers)->getJson('/api/exams/'.$examId)
            ->assertOk()->assertJsonPath('questions.0.metadata.figures.0.data.asset_id', $assetId)
            ->assertJsonPath('questions.0.metadata.figures.1.data.elements.0.type', 'arrow');
        $this->get($upload->json('preview_url'))->assertOk()->assertHeader('Content-Type', 'image/png');
    }

    public function test_matching_ordering_and_hotspot_questions_render_save_and_autograde_without_exposing_keys(): void
    {
        Storage::fake('private');
        $org = Organization::create(['id' => (string) Str::ulid(), 'name' => 'Cross-curriculum School', 'slug' => 'interactive-'.Str::lower(Str::random(8)), 'type' => 'school', 'status' => 'active']);
        $teacher = $this->user('Interactive author');
        $studentUser = $this->user('Interactive learner');
        foreach ([[$teacher, 'teacher'], [$studentUser, 'student']] as [$user,$role]) {
            OrganizationMembership::create(['id' => (string) Str::ulid(), 'organization_id' => $org->id, 'user_id' => $user->id, 'role_key' => $role, 'permissions' => [], 'status' => 'active']);
        }
        $student = Student::create(['id' => (string) Str::ulid(), 'organization_id' => $org->id, 'user_id' => $studentUser->id, 'student_number' => 'INT-1', 'first_name' => 'Learner', 'last_name' => 'One', 'grade' => 'grade-8', 'registration_status' => 'active']);
        $headers = ['X-Organization-ID' => $org->id, 'X-Organization-Role' => 'teacher'];
        $asset = $this->actingAs($teacher)->withHeaders($headers)->postJson('/api/exams/assets', ['file' => $this->tinyPng()])->assertCreated();
        $created = $this->actingAs($teacher)->withHeaders($headers)->postJson('/api/exams', [
            'title' => 'Cross-curricular interactive test', 'subject_area' => 'History and Language', 'grade_level' => 'Grade 8', 'academic_track' => 'General', 'duration_seconds' => 900, 'shuffle_questions' => false, 'shuffle_options' => false,
            'questions' => [
                ['type' => 'matching', 'prompt' => 'Match each term to its meaning.', 'points' => 2, 'answer_key' => ['L1' => 'B', 'L2' => 'A'], 'options' => [['key' => 'A', 'text' => 'A written historical record'], ['key' => 'B', 'text' => 'An ordered list of events']], 'metadata' => ['topic' => 'Vocabulary', 'interaction' => ['items' => [['key' => 'L1', 'text' => 'Timeline'], ['key' => 'L2', 'text' => 'Primary source']]]]],
                ['type' => 'ordering', 'prompt' => 'Arrange the inquiry steps in order.', 'points' => 3, 'answer_key' => ['C', 'A', 'B'], 'options' => [['key' => 'A', 'text' => 'Form a hypothesis'], ['key' => 'B', 'text' => 'Run the test'], ['key' => 'C', 'text' => 'Ask a question']]],
                ['type' => 'hotspot', 'prompt' => 'Select the marked region.', 'points' => 2, 'answer_key' => 'H2', 'metadata' => ['interaction' => ['multiple' => false, 'hotspots' => [['id' => 'H1', 'label' => 'North', 'x' => 20, 'y' => 35, 'radius' => 6], ['id' => 'H2', 'label' => 'South', 'x' => 74, 'y' => 68, 'radius' => 6]]], 'figures' => [['id' => 'map-image', 'type' => 'image', 'title' => 'Map', 'data' => ['asset_id' => $asset->json('asset_id'), 'alt' => 'Map with two target regions']]]]],
            ],
        ])->assertCreated();
        $examId = $created->json('exam.id');
        $this->actingAs($teacher)->withHeaders($headers)->postJson('/api/exams/'.$examId.'/publish')->assertOk();
        $studentHeaders = ['X-Organization-ID' => $org->id, 'X-Organization-Role' => 'student'];
        $attempt = $this->actingAs($studentUser)->withHeaders($studentHeaders)->postJson('/api/exams/'.$examId.'/attempts')->assertOk()
            ->assertJsonPath('questions.0.type', 'matching')->assertJsonPath('questions.0.interaction.items.0.text', 'Timeline')->assertJsonMissingPath('questions.0.answer_key');
        $attemptId = $attempt->json('attempt_id');
        $matchingId = $attempt->json('questions.0.id');
        $this->actingAs($studentUser)->withHeaders($studentHeaders)->putJson('/api/exam-attempts/'.$attemptId.'/answers', ['question_id' => $matchingId, 'answer' => ['L1' => 'B', 'L2' => 'B']])->assertUnprocessable();
        $this->actingAs($studentUser)->withHeaders($studentHeaders)->putJson('/api/exam-attempts/'.$attemptId.'/answers', ['question_id' => $matchingId, 'answer' => ['L1' => 'B', 'L2' => 'A']])->assertOk();
        $next = $this->actingAs($studentUser)->withHeaders($studentHeaders)->postJson('/api/exam-attempts/'.$attemptId.'/navigate', ['action' => 'next'])->assertOk()->assertJsonPath('questions.0.type', 'ordering');
        $this->actingAs($studentUser)->withHeaders($studentHeaders)->putJson('/api/exam-attempts/'.$attemptId.'/answers', ['question_id' => $next->json('questions.0.id'), 'answer' => ['C', 'A', 'B']])->assertOk();
        $hotspot = $this->actingAs($studentUser)->withHeaders($studentHeaders)->postJson('/api/exam-attempts/'.$attemptId.'/navigate', ['action' => 'next'])->assertOk()->assertJsonPath('questions.0.type', 'hotspot')->assertJsonPath('questions.0.interaction.hotspots.1.number', 2)->assertJsonMissingPath('questions.0.interaction.hotspots.1.label')->assertJsonMissingPath('questions.0.answer_key');
        $this->actingAs($studentUser)->withHeaders($studentHeaders)->putJson('/api/exam-attempts/'.$attemptId.'/answers', ['question_id' => $hotspot->json('questions.0.id'), 'answer' => 'H2'])->assertOk();
        $this->actingAs($studentUser)->withHeaders($studentHeaders)->postJson('/api/exam-attempts/'.$attemptId.'/submit')->assertOk()->assertJsonPath('status', 'graded')->assertJsonPath('score', '7.00');
        $this->assertSame($student->id, ExamAttempt::where('exam_id', $examId)->firstOrFail()->student_id);
    }

    private function tinyPng(): UploadedFile
    {
        $bytes = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAAAAAA6fptVAAAACklEQVR4nGNgAAAAAgABSK+kcQAAAABJRU5ErkJggg==');

        return UploadedFile::fake()->createWithContent('fixture.png', $bytes);
    }

    private function user(string $name): User
    {
        return User::create(['id' => (string) Str::ulid(), 'name' => $name, 'password' => 'long-test-password', 'status' => 'active', 'password_change_required' => false]);
    }
}
