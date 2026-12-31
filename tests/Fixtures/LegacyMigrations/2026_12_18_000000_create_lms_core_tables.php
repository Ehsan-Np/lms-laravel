<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('organizations', function (Blueprint $t) {
            $t->ulid('id')->primary();
            $t->string('name');
            $t->string('slug')->unique();
            $t->string('type')->default('school');
            $t->string('domain')->nullable()->unique();
            $t->json('branding')->nullable();
            $t->string('status')->default('pending');
            $t->json('settings')->nullable();
            $t->timestamps();
            $t->softDeletes();
        });
        Schema::create('users', function (Blueprint $t) {
            $t->ulid('id')->primary();
            $t->string('name');
            $t->string('phone', 20)->nullable()->index();
            $t->timestamp('phone_verified_at')->nullable();
            $t->text('national_id')->nullable();
            $t->char('national_id_hash', 64)->nullable()->unique();
            $t->string('email')->nullable()->index();
            $t->string('password');
            $t->boolean('password_change_required')->default(false);
            $t->string('status')->default('pending');
            $t->boolean('is_platform_admin')->default(false);
            $t->timestamp('approved_at')->nullable();
            $t->foreignUlid('approved_by')->nullable()->constrained('users')->nullOnDelete();
            $t->rememberToken();
            $t->timestamps();
            $t->softDeletes();
        });
        Schema::create('personal_access_tokens', function (Blueprint $t) {
            $t->id();
            $t->ulidMorphs('tokenable');
            $t->string('name');
            $t->string('token', 64)->unique();
            $t->text('abilities')->nullable();
            $t->timestamp('last_used_at')->nullable();
            $t->timestamp('expires_at')->nullable();
            $t->timestamps();
        });
        Schema::create('organization_memberships', function (Blueprint $t) {
            $t->ulid('id')->primary();
            $t->foreignUlid('organization_id')->constrained()->cascadeOnDelete();
            $t->foreignUlid('user_id')->constrained()->cascadeOnDelete();
            $t->string('role_key');
            $t->json('permissions')->nullable();
            $t->json('scope')->nullable();
            $t->string('status')->default('active');
            $t->timestamp('starts_at')->nullable();
            $t->timestamp('ends_at')->nullable();
            $t->timestamps();
            $t->unique(['organization_id', 'user_id', 'role_key']);
            $t->index(['user_id', 'status']);
        });
        Schema::create('families', function (Blueprint $t) {
            $t->ulid('id')->primary();
            $t->string('title')->nullable();
            $t->foreignUlid('created_by')->constrained('users')->restrictOnDelete();
            $t->string('registration_status')->default('draft');
            $t->foreignUlid('organization_id')->nullable()->constrained()->nullOnDelete();
            $t->timestamps();
            $t->softDeletes();
        });
        Schema::create('family_guardians', function (Blueprint $t) {
            $t->ulid('id')->primary();
            $t->foreignUlid('family_id')->constrained()->cascadeOnDelete();
            $t->foreignUlid('user_id')->nullable()->constrained()->nullOnDelete();
            $t->string('name');
            $t->text('national_id')->nullable();
            $t->char('national_id_hash', 64)->nullable()->index();
            $t->string('phone', 20)->nullable();
            $t->string('relationship');
            $t->boolean('is_primary')->default(false);
            $t->boolean('is_deceased')->default(false);
            $t->boolean('can_reset_student_password')->default(true);
            $t->boolean('can_pay')->default(true);
            $t->boolean('can_view_financials')->default(true);
            $t->string('verification_status')->default('declared');
            $t->timestamp('verified_at')->nullable();
            $t->timestamps();
            $t->softDeletes();
            $t->index(['family_id', 'relationship']);
        });
        Schema::create('students', function (Blueprint $t) {
            $t->ulid('id')->primary();
            $t->foreignUlid('organization_id')->constrained()->cascadeOnDelete();
            $t->foreignUlid('family_id')->nullable()->constrained()->nullOnDelete();
            $t->foreignUlid('user_id')->nullable()->constrained()->nullOnDelete();
            $t->string('student_number')->nullable();
            $t->text('national_id')->nullable();
            $t->char('national_id_hash', 64)->nullable()->index();
            $t->string('first_name');
            $t->string('last_name');
            $t->date('birth_date')->nullable();
            $t->string('gender')->nullable();
            $t->string('grade')->nullable();
            $t->longText('health_profile')->nullable();
            $t->longText('insurance_profile')->nullable();
            $t->longText('support_profile')->nullable();
            $t->string('registration_status')->default('pending');
            $t->timestamp('approved_at')->nullable();
            $t->foreignUlid('approved_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamps();
            $t->softDeletes();
            $t->unique(['organization_id', 'student_number']);
            $t->unique(['organization_id', 'national_id_hash']);
            $t->index(['organization_id', 'last_name', 'first_name']);
        });
        Schema::create('student_enrollments', function (Blueprint $t) {
            $t->ulid('id')->primary();
            $t->foreignUlid('organization_id')->constrained()->cascadeOnDelete();
            $t->foreignUlid('student_id')->constrained()->cascadeOnDelete();
            $t->string('academic_year');
            $t->string('grade');
            $t->string('class_name')->nullable();
            $t->string('status')->default('active');
            $t->date('starts_on')->nullable();
            $t->date('ends_on')->nullable();
            $t->timestamps();
            $t->index(['organization_id', 'academic_year', 'class_name'], 'enroll_org_year_class_idx');
        });
        Schema::create('organization_integrations', function (Blueprint $t) {
            $t->ulid('id')->primary();
            $t->foreignUlid('organization_id')->constrained()->cascadeOnDelete();
            $t->string('provider');
            $t->text('credentials');
            $t->json('settings')->nullable();
            $t->boolean('enabled')->default(false);
            $t->timestamp('last_tested_at')->nullable();
            $t->string('last_test_status')->nullable();
            $t->timestamps();
            $t->unique(['organization_id', 'provider']);
        });
        Schema::create('bot_connections', function (Blueprint $t) {
            $t->ulid('id')->primary();
            $t->foreignUlid('organization_id')->constrained()->cascadeOnDelete();
            $t->foreignUlid('user_id')->constrained()->cascadeOnDelete();
            $t->string('platform');
            $t->string('external_chat_id');
            $t->string('status')->default('active');
            $t->timestamp('connected_at')->nullable();
            $t->timestamp('last_seen_at')->nullable();
            $t->timestamps();
            $t->unique(['organization_id', 'user_id', 'platform']);
            $t->unique(['organization_id', 'platform', 'external_chat_id']);
        });
        Schema::create('notification_rules', function (Blueprint $t) {
            $t->ulid('id')->primary();
            $t->foreignUlid('organization_id')->constrained()->cascadeOnDelete();
            $t->string('event_key');
            $t->string('audience');
            $t->json('channels');
            $t->boolean('enabled')->default(true);
            $t->boolean('sms_fallback')->default(false);
            $t->boolean('immediate')->default(true);
            $t->timestamps();
            $t->unique(['organization_id', 'event_key', 'audience']);
        });
        Schema::create('lms_notifications', function (Blueprint $t) {
            $t->ulid('id')->primary();
            $t->foreignUlid('organization_id')->nullable()->constrained()->nullOnDelete();
            $t->foreignUlid('recipient_id')->constrained('users')->cascadeOnDelete();
            $t->string('event_key');
            $t->string('title');
            $t->text('body');
            $t->json('data')->nullable();
            $t->timestamp('read_at')->nullable();
            $t->timestamps();
            $t->index(['recipient_id', 'read_at']);
        });
        Schema::create('notification_deliveries', function (Blueprint $t) {
            $t->ulid('id')->primary();
            $t->foreignUlid('notification_id')->constrained('lms_notifications')->cascadeOnDelete();
            $t->string('channel');
            $t->string('provider')->nullable();
            $t->string('destination_hash', 64)->nullable();
            $t->string('status')->default('queued');
            $t->string('provider_message_id')->nullable();
            $t->text('error_message')->nullable();
            $t->unsignedSmallInteger('attempts')->default(0);
            $t->timestamp('sent_at')->nullable();
            $t->timestamp('delivered_at')->nullable();
            $t->timestamps();
            $t->index(['status', 'created_at']);
        });
        Schema::create('conversations', function (Blueprint $t) {
            $t->ulid('id')->primary();
            $t->foreignUlid('organization_id')->constrained()->cascadeOnDelete();
            $t->string('type')->default('direct');
            $t->string('title')->nullable();
            $t->foreignUlid('student_id')->nullable()->constrained()->nullOnDelete();
            $t->foreignUlid('created_by')->constrained('users')->restrictOnDelete();
            $t->boolean('is_locked')->default(false);
            $t->timestamps();
            $t->softDeletes();
        });
        Schema::create('conversation_members', function (Blueprint $t) {
            $t->id();
            $t->foreignUlid('conversation_id')->constrained()->cascadeOnDelete();
            $t->foreignUlid('user_id')->constrained()->cascadeOnDelete();
            $t->string('member_role')->default('member');
            $t->timestamp('last_read_at')->nullable();
            $t->timestamps();
            $t->unique(['conversation_id', 'user_id']);
        });
        Schema::create('messages', function (Blueprint $t) {
            $t->ulid('id')->primary();
            $t->foreignUlid('conversation_id')->constrained()->cascadeOnDelete();
            $t->foreignUlid('sender_id')->constrained('users')->restrictOnDelete();
            $t->text('body');
            $t->json('attachments')->nullable();
            $t->string('status')->default('sent');
            $t->timestamp('edited_at')->nullable();
            $t->timestamp('deleted_at')->nullable();
            $t->timestamps();
            $t->index(['conversation_id', 'created_at']);
        });
        Schema::create('notes', function (Blueprint $t) {
            $t->ulid('id')->primary();
            $t->foreignUlid('organization_id')->constrained()->cascadeOnDelete();
            $t->foreignUlid('student_id')->nullable()->constrained()->nullOnDelete();
            $t->foreignUlid('author_id')->constrained('users')->restrictOnDelete();
            $t->string('title')->nullable();
            $t->text('body');
            $t->string('visibility')->default('private');
            $t->timestamp('pinned_at')->nullable();
            $t->timestamps();
            $t->softDeletes();
        });
        Schema::create('reminders', function (Blueprint $t) {
            $t->ulid('id')->primary();
            $t->foreignUlid('organization_id')->constrained()->cascadeOnDelete();
            $t->foreignUlid('created_by')->constrained('users')->restrictOnDelete();
            $t->foreignUlid('student_id')->nullable()->constrained()->nullOnDelete();
            $t->string('title');
            $t->text('body')->nullable();
            $t->timestamp('remind_at');
            $t->string('status')->default('scheduled');
            $t->json('channels')->nullable();
            $t->timestamp('sent_at')->nullable();
            $t->timestamps();
            $t->index(['status', 'remind_at']);
        });
        Schema::create('announcements', function (Blueprint $t) {
            $t->ulid('id')->primary();
            $t->foreignUlid('organization_id')->constrained()->cascadeOnDelete();
            $t->foreignUlid('author_id')->constrained('users')->restrictOnDelete();
            $t->string('title');
            $t->text('body');
            $t->json('audience')->nullable();
            $t->json('channels')->nullable();
            $t->string('status')->default('draft');
            $t->timestamp('scheduled_at')->nullable();
            $t->timestamp('published_at')->nullable();
            $t->timestamps();
            $t->softDeletes();
        });
        Schema::create('invoices', function (Blueprint $t) {
            $t->ulid('id')->primary();
            $t->foreignUlid('organization_id')->constrained()->cascadeOnDelete();
            $t->foreignUlid('student_id')->constrained()->restrictOnDelete();
            $t->string('number')->unique();
            $t->string('title');
            $t->unsignedBigInteger('amount_rial');
            $t->unsignedBigInteger('paid_rial')->default(0);
            $t->date('due_date')->nullable();
            $t->string('status')->default('unpaid');
            $t->json('metadata')->nullable();
            $t->timestamps();
            $t->softDeletes();
            $t->index(['organization_id', 'student_id', 'status']);
        });
        Schema::create('payments', function (Blueprint $t) {
            $t->ulid('id')->primary();
            $t->foreignUlid('organization_id')->constrained()->cascadeOnDelete();
            $t->foreignUlid('invoice_id')->constrained()->restrictOnDelete();
            $t->foreignUlid('payer_id')->constrained('users')->restrictOnDelete();
            $t->string('provider');
            $t->unsignedBigInteger('amount_rial');
            $t->string('currency', 3)->default('IRR');
            $t->string('status')->default('initiated');
            $t->string('idempotency_key')->unique();
            $t->string('gateway_track_id')->nullable()->index();
            $t->string('gateway_reference')->nullable();
            $t->string('card_masked', 32)->nullable();
            $t->longText('gateway_payload')->nullable();
            $t->timestamp('verified_at')->nullable();
            $t->timestamps();
            $t->index(['invoice_id', 'status']);
        });
        Schema::create('exams', function (Blueprint $t) {
            $t->ulid('id')->primary();
            $t->foreignUlid('organization_id')->constrained()->cascadeOnDelete();
            $t->foreignUlid('created_by')->constrained('users')->restrictOnDelete();
            $t->string('title');
            $t->text('instructions')->nullable();
            $t->json('audience')->nullable();
            $t->timestamp('opens_at')->nullable();
            $t->timestamp('closes_at')->nullable();
            $t->unsignedInteger('duration_seconds');
            $t->unsignedSmallInteger('attempt_limit')->default(1);
            $t->boolean('shuffle_questions')->default(true);
            $t->boolean('shuffle_options')->default(true);
            $t->boolean('published')->default(false);
            $t->string('status')->default('draft');
            $t->timestamps();
            $t->softDeletes();
        });
        Schema::create('exam_questions', function (Blueprint $t) {
            $t->ulid('id')->primary();
            $t->foreignUlid('exam_id')->constrained()->cascadeOnDelete();
            $t->string('type');
            $t->text('prompt');
            $t->json('options')->nullable();
            $t->text('answer_key')->nullable();
            $t->decimal('points', 8, 2)->default(1);
            $t->unsignedInteger('position');
            $t->json('metadata')->nullable();
            $t->timestamps();
        });
        Schema::create('exam_attempts', function (Blueprint $t) {
            $t->ulid('id')->primary();
            $t->foreignUlid('exam_id')->constrained()->cascadeOnDelete();
            $t->foreignUlid('student_id')->constrained()->cascadeOnDelete();
            $t->unsignedSmallInteger('attempt_number');
            $t->timestamp('started_at');
            $t->timestamp('deadline_at');
            $t->timestamp('submitted_at')->nullable();
            $t->string('status')->default('in_progress');
            $t->decimal('score', 9, 2)->nullable();
            $t->json('question_order')->nullable();
            $t->json('option_order')->nullable();
            $t->timestamps();
            $t->unique(['exam_id', 'student_id', 'attempt_number']);
            $t->index(['exam_id', 'status']);
        });
        Schema::create('exam_answers', function (Blueprint $t) {
            $t->ulid('id')->primary();
            $t->foreignUlid('attempt_id')->constrained('exam_attempts')->cascadeOnDelete();
            $t->foreignUlid('question_id')->constrained('exam_questions')->cascadeOnDelete();
            $t->json('answer')->nullable();
            $t->timestamp('saved_at')->nullable();
            $t->decimal('points_awarded', 8, 2)->nullable();
            $t->text('feedback')->nullable();
            $t->timestamps();
            $t->unique(['attempt_id', 'question_id']);
        });
        Schema::create('audit_events', function (Blueprint $t) {
            $t->ulid('id')->primary();
            $t->foreignUlid('organization_id')->nullable()->constrained()->nullOnDelete();
            $t->foreignUlid('actor_id')->nullable()->constrained('users')->nullOnDelete();
            $t->string('event_key');
            $t->string('subject_type')->nullable();
            $t->string('subject_id')->nullable();
            $t->json('metadata')->nullable();
            $t->string('ip_hash', 64)->nullable();
            $t->timestamp('occurred_at')->useCurrent();
            $t->index(['organization_id', 'occurred_at']);
            $t->index(['actor_id', 'event_key']);
        });
    }

    public function down(): void
    {
        foreach (['audit_events', 'exam_answers', 'exam_attempts', 'exam_questions', 'exams', 'payments', 'invoices', 'announcements', 'reminders', 'notes', 'messages', 'conversation_members', 'conversations', 'notification_deliveries', 'lms_notifications', 'notification_rules', 'bot_connections', 'organization_integrations', 'student_enrollments', 'students', 'family_guardians', 'families', 'organization_memberships', 'personal_access_tokens', 'users', 'organizations'] as $table) {
            Schema::dropIfExists($table);
        }
    }
};
