<?php

namespace Tests\Feature;

use App\Models\OtpChallenge;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;

class InitialSchemaStructureTest extends TestCase
{
    use RefreshDatabase;

    public function test_single_initial_schema_contains_all_module_and_runtime_tables(): void
    {
        $tables = [
            'organizations', 'users', 'organization_memberships', 'students', 'families', 'classrooms',
            'conversations', 'messages', 'message_reports', 'courses', 'course_lessons', 'course_assignments',
            'assignment_submissions', 'attachments', 'exams', 'exam_attempts', 'family_documents',
            'notification_deliveries', 'audit_events', 'audit_chain_heads', 'otp_challenges', 'system_font_settings', 'system_font_faces', 'jobs',
            'job_batches', 'failed_jobs', 'lms_sessions', 'lms_cache', 'lms_cache_locks',
        ];

        foreach ($tables as $table) {
            $this->assertTrue(Schema::hasTable($table), "Initial schema is missing {$table}.");
        }
    }

    public function test_initial_schema_contains_the_final_class_exam_retention_and_attachment_columns(): void
    {
        foreach ([
            'student_enrollments' => ['classroom_id', 'class_name'],
            'conversations' => ['classroom_id'],
            'otp_challenges' => ['user_id'],
            'exams' => ['guest_access_enabled', 'guest_link_hash', 'allow_back_navigation', 'show_correct_answers_after_submit'],
            'exam_attempts' => ['student_id', 'guest_identity_hash', 'guest_attempt_token_hash', 'current_question_index'],
            'attachments' => ['assignment_submission_id', 'course_lesson_id', 'deleted_at'],
            'family_documents' => ['retention_hold_until'],
            'messages' => ['retention_hold_until'],
            'notification_rules' => ['defer_minutes'],
            'audit_events' => ['chain_key', 'previous_hash', 'record_hash'],
        ] as $table => $columns) {
            foreach ($columns as $column) {
                $this->assertTrue(Schema::hasColumn($table, $column), "Initial schema is missing {$table}.{$column}.");
            }
        }
    }

    public function test_otp_account_binding_is_nullable_and_nulls_on_user_deletion(): void
    {
        $user = User::create([
            'id' => (string) Str::ulid(),
            'name' => 'Schema test user',
            'password' => 'schema-test-password',
            'status' => 'active',
            'password_change_required' => false,
        ]);
        $challengeId = (string) Str::ulid();
        OtpChallenge::create([
            'id' => $challengeId,
            'user_id' => $user->id,
            'phone' => '09123456789',
            'purpose' => 'phone_change',
            'code_hash' => hash_hmac('sha256', '123456', (string) config('app.key')),
            'attempts' => 0,
            'expires_at' => now()->addMinutes(5),
        ]);

        $user->forceDelete();

        $this->assertNull(OtpChallenge::findOrFail($challengeId)->user_id);
        $this->assertDatabaseHas('otp_challenges', ['id' => $challengeId]);
    }
}
