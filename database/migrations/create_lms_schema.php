<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $existingTables = array_values(array_filter(
            Schema::getTableListing(schemaQualified: false),
            fn (string $table): bool => strtolower($table) !== 'migrations',
        ));
        $legacyUpgrade = $existingTables !== [];

        if ($legacyUpgrade && ! $this->isRecognizedLegacySchema()) {
            throw new RuntimeException(
                'The LMS baseline can only initialize an empty database or upgrade a recognized Schoolyar legacy schema. '
                .'This database does not match a supported migration lineage; no schema changes were applied.',
            );
        }

        $this->createIfMissing('organizations', function (Blueprint $t) {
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
        $this->createIfMissing('users', function (Blueprint $t) {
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
        $this->createIfMissing('personal_access_tokens', function (Blueprint $t) {
            $t->id();
            $t->ulidMorphs('tokenable');
            $t->string('name');
            $t->string('token', 64)->unique();
            $t->text('abilities')->nullable();
            $t->timestamp('last_used_at')->nullable();
            $t->timestamp('expires_at')->nullable();
            $t->timestamps();
        });
        $this->createIfMissing('organization_memberships', function (Blueprint $t) {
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
        $this->createIfMissing('families', function (Blueprint $t) {
            $t->ulid('id')->primary();
            $t->string('title')->nullable();
            $t->foreignUlid('created_by')->constrained('users')->restrictOnDelete();
            $t->string('registration_status')->default('draft');
            $t->string('rejection_reason', 1000)->nullable();
            $t->timestamp('reviewed_at')->nullable();
            $t->foreignUlid('reviewed_by')->nullable()->constrained('users')->nullOnDelete();
            $t->foreignUlid('organization_id')->nullable()->constrained()->nullOnDelete();
            $t->timestamps();
            $t->softDeletes();
        });
        $this->createIfMissing('family_guardians', function (Blueprint $t) {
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
        $this->createIfMissing('students', function (Blueprint $t) {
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
        $this->createIfMissing('classrooms', function (Blueprint $t) {
            $t->ulid('id')->primary();
            $t->foreignUlid('organization_id')->constrained()->cascadeOnDelete();
            $t->string('academic_year', 20);
            $t->string('grade', 40);
            $t->string('field_of_study', 120)->default('');
            $t->string('section_name', 60);
            $t->string('status', 20)->default('active');
            $t->timestamps();
            $t->unique(['organization_id', 'academic_year', 'grade', 'field_of_study', 'section_name'], 'classrooms_identity_unique');
            $t->index(['organization_id', 'status', 'grade']);
        });
        $this->createIfMissing('classroom_teachers', function (Blueprint $t) {
            $t->foreignUlid('classroom_id')->constrained('classrooms')->cascadeOnDelete();
            $t->foreignUlid('user_id')->constrained('users')->cascadeOnDelete();
            $t->timestamps();
            $t->primary(['classroom_id', 'user_id']);
        });
        $this->createIfMissing('student_enrollments', function (Blueprint $t) {
            $t->ulid('id')->primary();
            $t->foreignUlid('organization_id')->constrained()->cascadeOnDelete();
            $t->foreignUlid('student_id')->constrained()->cascadeOnDelete();
            $t->foreignUlid('classroom_id')->nullable()->constrained('classrooms')->nullOnDelete();
            $t->string('academic_year');
            $t->string('grade');
            $t->string('class_name')->nullable();
            $t->string('status')->default('active');
            $t->date('starts_on')->nullable();
            $t->date('ends_on')->nullable();
            $t->timestamps();
            $t->index(['organization_id', 'academic_year', 'class_name'], 'enroll_org_year_class_idx');
            $t->index(['organization_id', 'student_id', 'academic_year', 'status'], 'student_enrollments_current_class_index');
        });
        $this->createIfMissing('organization_integrations', function (Blueprint $t) {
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
        $this->createIfMissing('bot_connections', function (Blueprint $t) {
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
        $this->createIfMissing('notification_rules', function (Blueprint $t) {
            $t->ulid('id')->primary();
            $t->foreignUlid('organization_id')->constrained()->cascadeOnDelete();
            $t->string('event_key');
            $t->string('audience');
            $t->json('channels');
            $t->boolean('enabled')->default(true);
            $t->boolean('sms_fallback')->default(false);
            $t->boolean('immediate')->default(true);
            $t->unsignedSmallInteger('defer_minutes')->default(15);
            // Consolidated from 2026_12_18_000017_add_notification_rule_templates.
            $t->string('title_template', 160)->nullable();
            $t->text('body_template')->nullable();
            $t->timestamps();
            $t->unique(['organization_id', 'event_key', 'audience']);
        });
        $this->createIfMissing('lms_notifications', function (Blueprint $t) {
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
        $this->createIfMissing('notification_deliveries', function (Blueprint $t) {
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
        $this->createIfMissing('conversations', function (Blueprint $t) {
            $t->ulid('id')->primary();
            $t->foreignUlid('organization_id')->constrained()->cascadeOnDelete();
            $t->string('type')->default('direct');
            $t->string('title')->nullable();
            $t->foreignUlid('student_id')->nullable()->constrained()->nullOnDelete();
            $t->foreignUlid('classroom_id')->nullable()->constrained('classrooms')->nullOnDelete();
            $t->foreignUlid('created_by')->constrained('users')->restrictOnDelete();
            $t->boolean('is_locked')->default(false);
            $t->timestamps();
            $t->softDeletes();
            $t->index(['organization_id', 'classroom_id', 'updated_at'], 'conversations_classroom_activity_index');
        });
        $this->createIfMissing('conversation_members', function (Blueprint $t) {
            $t->id();
            $t->foreignUlid('conversation_id')->constrained()->cascadeOnDelete();
            $t->foreignUlid('user_id')->constrained()->cascadeOnDelete();
            $t->string('member_role')->default('member');
            $t->timestamp('last_read_at')->nullable();
            $t->timestamps();
            $t->unique(['conversation_id', 'user_id']);
        });
        $this->createIfMissing('messages', function (Blueprint $t) {
            $t->ulid('id')->primary();
            $t->foreignUlid('conversation_id')->constrained()->cascadeOnDelete();
            $t->foreignUlid('sender_id')->constrained('users')->restrictOnDelete();
            $t->text('body');
            $t->json('attachments')->nullable();
            $t->string('status')->default('sent');
            $t->timestamp('edited_at')->nullable();
            $t->timestamp('deleted_at')->nullable();
            $t->timestamp('retention_hold_until')->nullable()->index();
            $t->timestamps();
            $t->index(['conversation_id', 'created_at']);
        });
        $this->createIfMissing('notes', function (Blueprint $t) {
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
        $this->createIfMissing('reminders', function (Blueprint $t) {
            $t->ulid('id')->primary();
            $t->foreignUlid('organization_id')->constrained()->cascadeOnDelete();
            $t->foreignUlid('created_by')->constrained('users')->restrictOnDelete();
            $t->ulid('series_id')->nullable();
            $t->foreignUlid('student_id')->nullable()->constrained()->nullOnDelete();
            $t->string('title');
            $t->text('body')->nullable();
            $t->timestamp('remind_at');
            $t->string('recurrence', 16)->nullable();
            $t->date('recurrence_until')->nullable();
            $t->string('status')->default('scheduled');
            $t->json('channels')->nullable();
            $t->timestamp('sent_at')->nullable();
            $t->timestamps();
            $t->index(['status', 'remind_at']);
            $t->index(['series_id', 'status', 'remind_at'], 'reminders_series_status_due_index');
        });
        $this->createIfMissing('announcements', function (Blueprint $t) {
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
        $this->createIfMissing('invoices', function (Blueprint $t) {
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
        $this->createIfMissing('payments', function (Blueprint $t) {
            $t->ulid('id')->primary();
            $t->foreignUlid('organization_id')->constrained()->cascadeOnDelete();
            $t->foreignUlid('invoice_id')->constrained()->restrictOnDelete();
            $t->foreignUlid('payer_id')->constrained('users')->restrictOnDelete();
            $t->string('provider');
            $t->unsignedBigInteger('amount_rial');
            $t->string('currency', 3)->default('IRR');
            $t->string('status')->default('initiated');
            $t->string('idempotency_key');
            $t->string('gateway_track_id')->nullable()->index();
            $t->string('gateway_reference')->nullable();
            $t->string('card_masked', 32)->nullable();
            $t->longText('gateway_payload')->nullable();
            $t->timestamp('verified_at')->nullable();
            $t->timestamps();
            $t->index(['invoice_id', 'status']);
            $t->unique(['organization_id', 'payer_id', 'idempotency_key'], 'payments_org_payer_idempotency_unique');
        });
        $this->createIfMissing('exams', function (Blueprint $t) {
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
            // Alignment fields consolidated from 2026_12_18_000001_add_exam_subject_alignment_fields.
            $t->string('subject_area', 120)->nullable();
            $t->string('grade_level', 40)->nullable();
            $t->string('academic_track', 120)->nullable();
            $t->string('book_code', 24)->nullable();
            $t->string('school_year', 16)->nullable();
            $t->boolean('guest_access_enabled')->default(false);
            $t->longText('guest_link_token')->nullable();
            $t->char('guest_link_hash', 64)->nullable()->unique();
            $t->boolean('allow_back_navigation')->default(true);
            $t->boolean('allow_question_palette')->default(true);
            $t->boolean('allow_review_before_submit')->default(true);
            $t->boolean('allow_skip_unanswered')->default(true);
            $t->boolean('allow_answer_change')->default(true);
            $t->boolean('show_correct_answers_after_submit')->default(false);
            $t->timestamps();
            $t->softDeletes();
        });
        $this->createIfMissing('exam_questions', function (Blueprint $t) {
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
        $this->createIfMissing('exam_attempts', function (Blueprint $t) {
            $t->ulid('id')->primary();
            $t->foreignUlid('exam_id')->constrained()->cascadeOnDelete();
            $t->foreignUlid('student_id')->nullable()->constrained()->cascadeOnDelete();
            $t->string('guest_first_name', 100)->nullable();
            $t->string('guest_last_name', 100)->nullable();
            $t->char('guest_identity_hash', 64)->nullable();
            $t->char('guest_attempt_token_hash', 64)->nullable()->unique();
            $t->unsignedSmallInteger('attempt_number');
            $t->timestamp('started_at');
            $t->timestamp('deadline_at');
            $t->timestamp('submitted_at')->nullable();
            $t->string('status')->default('in_progress');
            $t->decimal('score', 9, 2)->nullable();
            $t->json('question_order')->nullable();
            $t->json('option_order')->nullable();
            $t->unsignedSmallInteger('current_question_index')->default(0);
            $t->boolean('review_mode')->default(false);
            $t->timestamps();
            $t->unique(['exam_id', 'student_id', 'attempt_number']);
            $t->index(['exam_id', 'status']);
            $t->index(['exam_id', 'guest_identity_hash', 'attempt_number'], 'exam_guest_attempt_identity_idx');
        });
        $this->createIfMissing('exam_answers', function (Blueprint $t) {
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
        $this->createIfMissing('audit_events', function (Blueprint $t) {
            $t->ulid('id')->primary();
            $t->foreignUlid('organization_id')->nullable()->constrained()->nullOnDelete();
            $t->foreignUlid('actor_id')->nullable()->constrained('users')->nullOnDelete();
            $t->char('chain_key', 64)->nullable();
            $t->string('event_key');
            $t->string('subject_type')->nullable();
            $t->string('subject_id')->nullable();
            $t->json('metadata')->nullable();
            $t->string('ip_hash', 64)->nullable();
            $t->timestamp('occurred_at')->useCurrent();
            $t->char('previous_hash', 64)->nullable();
            $t->char('record_hash', 64)->nullable();
            $t->index(['organization_id', 'occurred_at']);
            $t->index(['actor_id', 'event_key']);
            $t->index(['chain_key', 'occurred_at', 'id'], 'audit_events_chain_sequence_index');
        });
        $this->createIfMissing('audit_chain_heads', function (Blueprint $t) {
            $t->char('chain_key', 64)->primary();
            $t->char('last_hash', 64)->nullable();
            $t->timestamp('updated_at')->nullable();
        });

        $this->createFeatureTables();
        $this->upgradeRecognizedLegacyTables($legacyUpgrade);
        $this->recordMigrationMode('create_lms_schema', $legacyUpgrade ? 'legacy_upgrade' : 'fresh_install', []);
    }

    private function createIfMissing(string $table, Closure $definition): void
    {
        if (! Schema::hasTable($table)) {
            Schema::create($table, $definition);
        }
    }

    private function isRecognizedLegacySchema(): bool
    {
        if (! Schema::hasTable('migrations')) {
            return false;
        }

        foreach (['organizations', 'users', 'students', 'payments', 'attachments', 'otp_challenges'] as $table) {
            if (! Schema::hasTable($table)) {
                return false;
            }
        }

        foreach ([
            '2026_12_18_000000_create_lms_core_tables',
            '2026_12_18_000001_create_otp_and_bot_link_tokens',
            '2026_12_18_000002_create_attachments_table',
        ] as $migration) {
            if (! DB::table('migrations')->where('migration', $migration)->exists()) {
                return false;
            }
        }

        foreach ([
            'organizations' => ['id', 'name', 'slug'],
            'users' => ['id', 'name', 'password', 'status'],
            'students' => ['id', 'organization_id', 'first_name', 'last_name'],
            'payments' => ['id', 'organization_id', 'invoice_id', 'payer_id', 'idempotency_key'],
            'attachments' => ['id', 'organization_id', 'uploader_id', 'disk_path'],
            'otp_challenges' => ['id', 'phone', 'purpose', 'code_hash', 'expires_at'],
        ] as $table => $columns) {
            foreach ($columns as $column) {
                if (! Schema::hasColumn($table, $column)) {
                    return false;
                }
            }
        }

        return true;
    }

    private function upgradeRecognizedLegacyTables(bool $legacyUpgrade): void
    {
        if (! $legacyUpgrade) {
            return;
        }

        $this->upgradeAttachments();
        $this->upgradeAuditEvents();
        $this->upgradeConversations();
        $this->upgradeExamAttempts();
        $this->upgradeExams();
        $this->upgradeFamilies();
        $this->upgradeMessages();
        $this->upgradeNotificationRules();
        $this->upgradeOtpChallenges();
        $this->upgradePayments();
        $this->upgradeReminders();
        $this->upgradeStudentEnrollments();
    }

    private function upgradeAttachments(): void
    {
        Schema::table('attachments', function (Blueprint $table): void {
            if (! Schema::hasColumn('attachments', 'assignment_submission_id')) {
                $table->foreignUlid('assignment_submission_id')->nullable()->constrained('assignment_submissions')->nullOnDelete();
            }
            if (! Schema::hasColumn('attachments', 'course_lesson_id')) {
                $table->foreignUlid('course_lesson_id')->nullable()->constrained('course_lessons')->nullOnDelete();
            }
            if (! Schema::hasColumn('attachments', 'deleted_at')) {
                $table->softDeletes();
            }
        });

        $this->ensureForeignKey('attachments', 'assignment_submission_id', 'assignment_submissions', 'set null');
        $this->ensureForeignKey('attachments', 'course_lesson_id', 'course_lessons', 'set null');
        $this->addIndexIfMissing('attachments', ['assignment_submission_id', 'created_at'], 'attachments_assignment_created_index');
        $this->addIndexIfMissing('attachments', ['course_lesson_id', 'created_at'], 'attachments_lesson_created_index');
    }

    private function upgradeAuditEvents(): void
    {
        Schema::table('audit_events', function (Blueprint $table): void {
            if (! Schema::hasColumn('audit_events', 'chain_key')) {
                $table->char('chain_key', 64)->nullable();
            }
            if (! Schema::hasColumn('audit_events', 'previous_hash')) {
                $table->char('previous_hash', 64)->nullable();
            }
            if (! Schema::hasColumn('audit_events', 'record_hash')) {
                $table->char('record_hash', 64)->nullable();
            }
        });

        $this->addIndexIfMissing('audit_events', ['chain_key', 'occurred_at', 'id'], 'audit_events_chain_sequence_index');
    }

    private function upgradeConversations(): void
    {
        Schema::table('conversations', function (Blueprint $table): void {
            if (! Schema::hasColumn('conversations', 'classroom_id')) {
                $table->foreignUlid('classroom_id')->nullable()->constrained('classrooms')->nullOnDelete();
            }
        });

        $this->ensureForeignKey('conversations', 'classroom_id', 'classrooms', 'set null');
        $this->addIndexIfMissing('conversations', ['organization_id', 'classroom_id', 'updated_at'], 'conversations_classroom_activity_index');
    }

    private function upgradeExamAttempts(): void
    {
        Schema::table('exam_attempts', function (Blueprint $table): void {
            if (Schema::hasColumn('exam_attempts', 'student_id')) {
                $student = collect(Schema::getColumns('exam_attempts'))->firstWhere('name', 'student_id');
                if ($student && ! $student['nullable']) {
                    $table->foreignUlid('student_id')->nullable()->change();
                }
            }
            if (! Schema::hasColumn('exam_attempts', 'guest_first_name')) {
                $table->string('guest_first_name', 100)->nullable();
            }
            if (! Schema::hasColumn('exam_attempts', 'guest_last_name')) {
                $table->string('guest_last_name', 100)->nullable();
            }
            if (! Schema::hasColumn('exam_attempts', 'guest_identity_hash')) {
                $table->char('guest_identity_hash', 64)->nullable();
            }
            if (! Schema::hasColumn('exam_attempts', 'guest_attempt_token_hash')) {
                $table->char('guest_attempt_token_hash', 64)->nullable();
            }
            if (! Schema::hasColumn('exam_attempts', 'current_question_index')) {
                $table->unsignedSmallInteger('current_question_index')->default(0);
            }
            if (! Schema::hasColumn('exam_attempts', 'review_mode')) {
                $table->boolean('review_mode')->default(false);
            }
        });

        $this->ensureForeignKey('exam_attempts', 'student_id', 'students', 'cascade');
        $this->addIndexIfMissing('exam_attempts', ['guest_attempt_token_hash'], 'exam_attempts_guest_attempt_token_hash_unique', true);
        $this->addIndexIfMissing('exam_attempts', ['exam_id', 'guest_identity_hash', 'attempt_number'], 'exam_guest_attempt_identity_idx');
    }

    private function upgradeExams(): void
    {
        Schema::table('exams', function (Blueprint $table): void {
            foreach ([
                'subject_area' => fn () => $table->string('subject_area', 120)->nullable(),
                'grade_level' => fn () => $table->string('grade_level', 40)->nullable(),
                'academic_track' => fn () => $table->string('academic_track', 120)->nullable(),
                'book_code' => fn () => $table->string('book_code', 24)->nullable(),
                'school_year' => fn () => $table->string('school_year', 16)->nullable(),
                'guest_access_enabled' => fn () => $table->boolean('guest_access_enabled')->default(false),
                'guest_link_token' => fn () => $table->longText('guest_link_token')->nullable(),
                'guest_link_hash' => fn () => $table->char('guest_link_hash', 64)->nullable(),
                'allow_back_navigation' => fn () => $table->boolean('allow_back_navigation')->default(true),
                'allow_question_palette' => fn () => $table->boolean('allow_question_palette')->default(true),
                'allow_review_before_submit' => fn () => $table->boolean('allow_review_before_submit')->default(true),
                'allow_skip_unanswered' => fn () => $table->boolean('allow_skip_unanswered')->default(true),
                'allow_answer_change' => fn () => $table->boolean('allow_answer_change')->default(true),
                'show_correct_answers_after_submit' => fn () => $table->boolean('show_correct_answers_after_submit')->default(false),
            ] as $column => $add) {
                if (! Schema::hasColumn('exams', $column)) {
                    $add();
                }
            }
        });

        $this->addIndexIfMissing('exams', ['guest_link_hash'], 'exams_guest_link_hash_unique', true);
    }

    private function upgradeFamilies(): void
    {
        Schema::table('families', function (Blueprint $table): void {
            if (! Schema::hasColumn('families', 'rejection_reason')) {
                $table->string('rejection_reason', 1000)->nullable();
            }
            if (! Schema::hasColumn('families', 'reviewed_at')) {
                $table->timestamp('reviewed_at')->nullable();
            }
            if (! Schema::hasColumn('families', 'reviewed_by')) {
                $table->foreignUlid('reviewed_by')->nullable()->constrained('users')->nullOnDelete();
            }
        });

        $this->ensureForeignKey('families', 'reviewed_by', 'users', 'set null');
    }

    private function upgradeMessages(): void
    {
        Schema::table('messages', function (Blueprint $table): void {
            if (! Schema::hasColumn('messages', 'retention_hold_until')) {
                $table->timestamp('retention_hold_until')->nullable();
            }
        });

        $this->addIndexIfMissing('messages', ['retention_hold_until'], 'messages_retention_hold_until_index');
    }

    private function upgradeNotificationRules(): void
    {
        Schema::table('notification_rules', function (Blueprint $table): void {
            if (! Schema::hasColumn('notification_rules', 'defer_minutes')) {
                $table->unsignedSmallInteger('defer_minutes')->default(15);
            }
            if (! Schema::hasColumn('notification_rules', 'title_template')) {
                $table->string('title_template', 160)->nullable();
            }
            if (! Schema::hasColumn('notification_rules', 'body_template')) {
                $table->text('body_template')->nullable();
            }
        });
    }

    private function upgradeOtpChallenges(): void
    {
        Schema::table('otp_challenges', function (Blueprint $table): void {
            if (! Schema::hasColumn('otp_challenges', 'user_id')) {
                $table->foreignUlid('user_id')->nullable()->constrained('users')->nullOnDelete();
            }
        });

        $this->ensureForeignKey('otp_challenges', 'user_id', 'users', 'set null');
        $this->addIndexIfMissing('otp_challenges', ['user_id', 'purpose', 'created_at'], 'otp_user_purpose_created_index');
        DB::table('otp_challenges')->whereNull('user_id')->where('expires_at', '>', now())->update(['expires_at' => now()]);
    }

    private function upgradePayments(): void
    {
        if (Schema::hasIndex('payments', 'payments_idempotency_key_unique')) {
            Schema::table('payments', fn (Blueprint $table) => $table->dropUnique('payments_idempotency_key_unique'));
        }

        $this->addIndexIfMissing('payments', ['organization_id', 'payer_id', 'idempotency_key'], 'payments_org_payer_idempotency_unique', true);
    }

    private function upgradeReminders(): void
    {
        Schema::table('reminders', function (Blueprint $table): void {
            if (! Schema::hasColumn('reminders', 'series_id')) {
                $table->ulid('series_id')->nullable();
            }
            if (! Schema::hasColumn('reminders', 'recurrence')) {
                $table->string('recurrence', 16)->nullable();
            }
            if (! Schema::hasColumn('reminders', 'recurrence_until')) {
                $table->date('recurrence_until')->nullable();
            }
        });

        $this->addIndexIfMissing('reminders', ['series_id', 'status', 'remind_at'], 'reminders_series_status_due_index');
    }

    private function upgradeStudentEnrollments(): void
    {
        Schema::table('student_enrollments', function (Blueprint $table): void {
            if (! Schema::hasColumn('student_enrollments', 'classroom_id')) {
                $table->foreignUlid('classroom_id')->nullable()->constrained('classrooms')->nullOnDelete();
            }
        });

        $this->ensureForeignKey('student_enrollments', 'classroom_id', 'classrooms', 'set null');
        $this->addIndexIfMissing('student_enrollments', ['organization_id', 'student_id', 'academic_year', 'status'], 'student_enrollments_current_class_index');
    }

    private function ensureForeignKey(string $table, string $column, string $referencedTable, string $onDelete): void
    {
        foreach (Schema::getForeignKeys($table) as $foreignKey) {
            if (($foreignKey['columns'] ?? []) === [$column] && ($foreignKey['foreign_table'] ?? null) === $referencedTable) {
                return;
            }
        }

        Schema::table($table, function (Blueprint $blueprint) use ($column, $referencedTable, $onDelete): void {
            $foreign = $blueprint->foreign($column)->references('id')->on($referencedTable);
            $foreign->{$onDelete === 'set null' ? 'nullOnDelete' : 'cascadeOnDelete'}();
        });
    }

    private function addIndexIfMissing(string $table, array $columns, string $name, bool $unique = false): void
    {
        foreach (Schema::getIndexes($table) as $index) {
            if (($index['columns'] ?? []) === $columns && (bool) ($index['unique'] ?? false) === $unique) {
                return;
            }
        }

        if (Schema::hasIndex($table, $name)) {
            return;
        }

        Schema::table($table, function (Blueprint $blueprint) use ($columns, $name, $unique): void {
            $unique ? $blueprint->unique($columns, $name) : $blueprint->index($columns, $name);
        });
    }

    private function recordMigrationMode(string $migration, string $mode, array $createdObjects): void
    {
        $this->createIfMissing('lms_migration_modes', function (Blueprint $table): void {
            $table->string('migration_name', 120)->primary();
            $table->string('mode', 32);
            $table->json('created_objects')->nullable();
            $table->timestamps();
        });

        DB::table('lms_migration_modes')->updateOrInsert(
            ['migration_name' => $migration],
            ['mode' => $mode, 'created_objects' => json_encode($createdObjects, JSON_THROW_ON_ERROR), 'updated_at' => now(), 'created_at' => now()],
        );
    }

    private function createFeatureTables(): void
    {
        $this->createIfMissing('otp_challenges', function (Blueprint $t) {
            $t->ulid('id')->primary();
            $t->foreignUlid('user_id')->nullable()->constrained('users')->nullOnDelete();
            $t->string('phone', 20)->index();
            $t->string('purpose');
            $t->char('code_hash', 64);
            $t->unsignedTinyInteger('attempts')->default(0);
            $t->timestamp('expires_at');
            $t->timestamp('verified_at')->nullable();
            $t->string('provider')->nullable();
            $t->timestamps();
            $t->index(['phone', 'purpose', 'expires_at']);
            $t->index(['user_id', 'purpose', 'created_at'], 'otp_user_purpose_created_index');
        });
        $this->createIfMissing('bot_link_tokens', function (Blueprint $t) {
            $t->ulid('id')->primary();
            $t->foreignUlid('organization_id')->constrained()->cascadeOnDelete();
            $t->foreignUlid('user_id')->constrained()->cascadeOnDelete();
            $t->string('platform');
            $t->char('token_hash', 64)->unique();
            $t->timestamp('expires_at');
            $t->timestamp('used_at')->nullable();
            $t->timestamps();
            $t->index(['user_id', 'platform', 'expires_at']);
        });
        $this->createIfMissing('password_reset_audits', function (Blueprint $t) {
            $t->ulid('id')->primary();
            $t->foreignUlid('organization_id')->nullable()->constrained()->nullOnDelete();
            $t->foreignUlid('target_user_id')->constrained('users')->cascadeOnDelete();
            $t->foreignUlid('actor_id')->nullable()->constrained('users')->nullOnDelete();
            $t->string('actor_type');
            $t->string('reason')->nullable();
            $t->timestamp('occurred_at')->useCurrent();
        });

        $this->createIfMissing('courses', function (Blueprint $t) {
            $t->ulid('id')->primary();
            $t->foreignUlid('organization_id')->constrained()->cascadeOnDelete();
            $t->foreignUlid('created_by')->constrained('users')->restrictOnDelete();
            $t->string('title', 200);
            $t->text('description')->nullable();
            $t->string('subject', 120)->nullable();
            $t->json('audience')->nullable();
            $t->string('status')->default('draft');
            $t->timestamp('published_at')->nullable();
            $t->timestamps();
            $t->softDeletes();
            $t->index(['organization_id', 'status', 'created_at']);
        });
        $this->createIfMissing('course_lessons', function (Blueprint $t) {
            $t->ulid('id')->primary();
            $t->foreignUlid('course_id')->constrained()->cascadeOnDelete();
            $t->string('title', 200);
            $t->longText('body')->nullable();
            $t->string('content_type')->default('text');
            $t->string('resource_url', 2048)->nullable();
            $t->unsignedInteger('position')->default(1);
            $t->boolean('is_published')->default(true);
            $t->timestamps();
            $t->softDeletes();
            $t->index(['course_id', 'position']);
        });
        $this->createIfMissing('course_enrollments', function (Blueprint $t) {
            $t->ulid('id')->primary();
            $t->foreignUlid('course_id')->constrained()->cascadeOnDelete();
            $t->foreignUlid('student_id')->constrained()->cascadeOnDelete();
            $t->string('status')->default('active');
            $t->foreignUlid('enrolled_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamp('enrolled_at')->nullable();
            $t->timestamps();
            $t->unique(['course_id', 'student_id']);
            $t->index(['student_id', 'status']);
        });
        $this->createIfMissing('lesson_progress', function (Blueprint $t) {
            $t->ulid('id')->primary();
            $t->foreignUlid('lesson_id')->constrained('course_lessons')->cascadeOnDelete();
            $t->foreignUlid('student_id')->constrained()->cascadeOnDelete();
            $t->foreignUlid('updated_by')->constrained('users')->restrictOnDelete();
            $t->timestamp('completed_at')->nullable();
            $t->timestamps();
            $t->unique(['lesson_id', 'student_id']);
        });
        $this->createIfMissing('course_assignments', function (Blueprint $t) {
            $t->ulid('id')->primary();
            $t->foreignUlid('course_id')->constrained()->cascadeOnDelete();
            $t->foreignUlid('created_by')->constrained('users')->restrictOnDelete();
            $t->string('title', 200);
            $t->longText('instructions')->nullable();
            $t->decimal('points', 8, 2)->default(100);
            $t->timestamp('due_at')->nullable();
            $t->boolean('allow_late')->default(false);
            $t->string('status', 24)->default('draft');
            $t->timestamp('published_at')->nullable();
            $t->timestamps();
            $t->softDeletes();
            $t->index(['course_id', 'status', 'due_at']);
        });
        $this->createIfMissing('assignment_submissions', function (Blueprint $t) {
            $t->ulid('id')->primary();
            $t->foreignUlid('assignment_id')->constrained('course_assignments')->cascadeOnDelete();
            $t->foreignUlid('student_id')->constrained()->cascadeOnDelete();
            $t->longText('body')->nullable();
            $t->timestamp('submitted_at')->nullable();
            $t->decimal('score', 8, 2)->nullable();
            $t->text('feedback')->nullable();
            $t->foreignUlid('graded_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamp('graded_at')->nullable();
            $t->timestamps();
            $t->unique(['assignment_id', 'student_id']);
            $t->index(['student_id', 'submitted_at']);
        });
        $this->createIfMissing('course_revisions', function (Blueprint $t) {
            $t->ulid('id')->primary();
            $t->foreignUlid('course_id')->constrained()->cascadeOnDelete();
            $t->unsignedInteger('revision_number');
            $t->foreignUlid('changed_by')->nullable()->constrained('users')->nullOnDelete();
            $t->string('change_type', 40);
            $t->json('snapshot');
            $t->timestamp('created_at')->useCurrent();
            $t->unique(['course_id', 'revision_number']);
            $t->index(['course_id', 'created_at']);
        });
        $this->createIfMissing('attachments', function (Blueprint $t) {
            $t->ulid('id')->primary();
            $t->foreignUlid('organization_id')->constrained()->cascadeOnDelete();
            $t->foreignUlid('uploader_id')->constrained('users')->cascadeOnDelete();
            $t->foreignUlid('conversation_id')->nullable()->constrained()->nullOnDelete();
            $t->foreignUlid('assignment_submission_id')->nullable()->constrained('assignment_submissions')->nullOnDelete();
            $t->foreignUlid('course_lesson_id')->nullable()->constrained('course_lessons')->nullOnDelete();
            $t->string('disk_path')->unique();
            $t->string('original_name');
            $t->string('mime_type', 150);
            $t->unsignedBigInteger('size_bytes');
            $t->timestamps();
            $t->softDeletes();
            $t->index(['organization_id', 'uploader_id', 'created_at']);
            $t->index(['assignment_submission_id', 'created_at'], 'attachments_assignment_created_index');
            $t->index(['course_lesson_id', 'created_at'], 'attachments_lesson_created_index');
        });
        $this->createIfMissing('attachment_prune_queue', function (Blueprint $t) {
            $t->ulid('id')->primary();
            $t->string('attachment_id', 26)->index();
            $t->string('disk_path', 500);
            $t->unsignedInteger('attempts')->default(0);
            $t->string('last_error_class', 120)->nullable();
            $t->timestamps();
            $t->index('created_at');
        });
        $this->createIfMissing('message_reports', function (Blueprint $t) {
            $t->ulid('id')->primary();
            $t->foreignUlid('organization_id')->constrained()->cascadeOnDelete();
            $t->foreignUlid('conversation_id')->constrained()->cascadeOnDelete();
            $t->foreignUlid('message_id')->constrained()->cascadeOnDelete();
            $t->foreignUlid('reporter_id')->constrained('users')->cascadeOnDelete();
            $t->text('reason');
            $t->string('status', 24)->default('open');
            $t->foreignUlid('reviewed_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamp('reviewed_at')->nullable();
            $t->text('resolution_note')->nullable();
            $t->timestamps();
            $t->unique(['message_id', 'reporter_id']);
            $t->index(['organization_id', 'status', 'created_at']);
        });
        $this->createIfMissing('family_documents', function (Blueprint $t) {
            $t->ulid('id')->primary();
            $t->foreignUlid('organization_id')->constrained()->cascadeOnDelete();
            $t->foreignUlid('family_id')->constrained()->cascadeOnDelete();
            $t->foreignUlid('student_id')->nullable()->constrained()->nullOnDelete();
            $t->foreignUlid('uploaded_by')->constrained('users')->restrictOnDelete();
            $t->string('document_type', 60);
            $t->string('disk_path')->unique();
            $t->text('original_name');
            $t->string('mime_type', 150);
            $t->unsignedBigInteger('size_bytes');
            $t->string('review_status', 24)->default('pending');
            $t->text('review_note')->nullable();
            $t->foreignUlid('reviewed_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamp('reviewed_at')->nullable();
            $t->timestamp('retention_hold_until')->nullable()->index();
            $t->timestamps();
            $t->softDeletes();
            $t->index(['organization_id', 'family_id', 'review_status']);
        });
        $this->createIfMissing('family_appeals', function (Blueprint $t) {
            $t->ulid('id')->primary();
            $t->foreignUlid('organization_id')->constrained()->cascadeOnDelete();
            $t->foreignUlid('family_id')->constrained()->cascadeOnDelete();
            $t->foreignUlid('submitted_by')->constrained('users')->restrictOnDelete();
            $t->text('reason');
            $t->string('status', 24)->default('open');
            $t->text('resolution_note')->nullable();
            $t->foreignUlid('reviewed_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamp('reviewed_at')->nullable();
            $t->timestamps();
            $t->index(['organization_id', 'status', 'created_at']);
            $t->index(['family_id', 'status']);
        });
        $this->createIfMissing('family_change_requests', function (Blueprint $t) {
            $t->ulid('id')->primary();
            $t->foreignUlid('organization_id')->constrained()->cascadeOnDelete();
            $t->foreignUlid('family_id')->constrained()->cascadeOnDelete();
            $t->foreignUlid('submitted_by')->constrained('users')->restrictOnDelete();
            $t->text('reason');
            $t->longText('proposed_changes');
            $t->string('status', 24)->default('pending');
            $t->text('review_note')->nullable();
            $t->foreignUlid('reviewed_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamp('reviewed_at')->nullable();
            $t->timestamps();
            $t->index(['organization_id', 'status', 'created_at']);
            $t->index(['family_id', 'status']);
        });
        $this->createIfMissing('jobs', function (Blueprint $t) {
            $t->bigIncrements('id');
            $t->string('queue')->index();
            $t->longText('payload');
            $t->unsignedTinyInteger('attempts');
            $t->unsignedInteger('reserved_at')->nullable();
            $t->unsignedInteger('available_at');
            $t->unsignedInteger('created_at');
        });
        $this->createIfMissing('job_batches', function (Blueprint $t) {
            $t->string('id')->primary();
            $t->string('name');
            $t->integer('total_jobs');
            $t->integer('pending_jobs');
            $t->integer('failed_jobs');
            $t->longText('failed_job_ids');
            $t->mediumText('options')->nullable();
            $t->integer('cancelled_at')->nullable();
            $t->integer('created_at');
            $t->integer('finished_at')->nullable();
        });
        $this->createIfMissing('failed_jobs', function (Blueprint $t) {
            $t->bigIncrements('id');
            $t->string('uuid')->unique();
            $t->text('connection');
            $t->text('queue');
            $t->longText('payload');
            $t->longText('exception');
            $t->timestamp('failed_at')->useCurrent();
        });
        $this->createIfMissing('lms_sessions', function (Blueprint $t) {
            $t->string('id')->primary();
            $t->string('user_id', 64)->nullable()->index();
            $t->string('ip_address', 45)->nullable();
            $t->text('user_agent')->nullable();
            $t->longText('payload');
            $t->integer('last_activity')->index();
        });
        $this->createIfMissing('lms_cache', function (Blueprint $t) {
            $t->string('key')->primary();
            $t->mediumText('value');
            $t->integer('expiration')->index();
        });
        $this->createIfMissing('lms_cache_locks', function (Blueprint $t) {
            $t->string('key')->primary();
            $t->string('owner');
            $t->integer('expiration')->index();
        });

        // Consolidated schema tables, in dependency order.
        // Source historical migration: 2026_12_18_000002_create_exam_question_assets_table.
        $this->createIfMissing('exam_question_assets', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('organization_id')->constrained()->cascadeOnDelete();
            $table->foreignUlid('uploaded_by')->constrained('users')->restrictOnDelete();
            $table->foreignUlid('exam_id')->nullable()->constrained('exams')->nullOnDelete();
            $table->string('storage_path', 500)->unique();
            $table->string('original_name', 180);
            $table->string('mime_type', 80);
            $table->unsignedInteger('size_bytes');
            $table->char('sha256', 64);
            $table->timestamps();
            $table->index(['organization_id', 'exam_id']);
        });

        // Consolidated from 2026_12_18_000003_create_timetabling_tables.
        $this->createIfMissing('timetable_periods', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('organization_id')->constrained()->cascadeOnDelete();
            $table->string('academic_year', 20);
            $table->unsignedInteger('config_version')->default(1);
            $table->unsignedTinyInteger('day_of_week'); // 0=Saturday ... 6=Friday
            $table->unsignedTinyInteger('period_number');
            $table->string('label', 40)->nullable();
            $table->time('starts_at');
            $table->time('ends_at');
            $table->boolean('is_teaching')->default(true);
            $table->timestamps();
            $table->unique(['organization_id', 'academic_year', 'config_version', 'day_of_week', 'period_number'], 'timetable_period_identity');
            $table->index(['organization_id', 'academic_year', 'config_version', 'is_teaching'], 'timetable_period_lookup_idx');
        });

        $this->createIfMissing('timetable_rooms', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('organization_id')->constrained()->cascadeOnDelete();
            $table->string('academic_year', 20);
            $table->unsignedInteger('config_version')->default(1);
            $table->string('name', 100);
            $table->string('room_type', 80)->default('standard');
            $table->unsignedSmallInteger('capacity')->nullable();
            $table->boolean('active')->default(true);
            $table->timestamps();
            $table->unique(['organization_id', 'academic_year', 'config_version', 'name'], 'timetable_room_name_unique');
            $table->index(['organization_id', 'active', 'room_type']);
        });

        $this->createIfMissing('classroom_timetable_rooms', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('organization_id')->constrained()->cascadeOnDelete();
            $table->string('academic_year', 20);
            $table->unsignedInteger('config_version')->default(1);
            $table->foreignUlid('classroom_id')->constrained('classrooms')->cascadeOnDelete();
            $table->foreignUlid('room_id')->constrained('timetable_rooms')->restrictOnDelete();
            $table->timestamps();
            $table->unique(['organization_id', 'academic_year', 'config_version', 'classroom_id'], 'classroom_timetable_room_unique');
            $table->index(['organization_id', 'academic_year', 'config_version', 'room_id'], 'classroom_timetable_room_lookup_idx');
        });

        $this->createIfMissing('teacher_availabilities', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('organization_id')->constrained()->cascadeOnDelete();
            $table->string('academic_year', 20);
            $table->unsignedInteger('config_version')->default(1);
            $table->foreignUlid('teacher_user_id')->constrained('users')->cascadeOnDelete();
            $table->foreignUlid('timetable_period_id')->constrained('timetable_periods')->cascadeOnDelete();
            $table->timestamps();
            $table->unique(['organization_id', 'academic_year', 'config_version', 'teacher_user_id', 'timetable_period_id'], 'teacher_availability_unique');
            $table->index(['organization_id', 'academic_year', 'config_version', 'teacher_user_id'], 'teacher_availability_lookup_idx');
        });

        $this->createIfMissing('teacher_timetable_limits', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('organization_id')->constrained()->cascadeOnDelete();
            $table->string('academic_year', 20);
            $table->unsignedInteger('config_version')->default(1);
            $table->foreignUlid('teacher_user_id')->constrained('users')->cascadeOnDelete();
            $table->unsignedTinyInteger('max_weekly_sessions')->nullable();
            $table->unsignedTinyInteger('max_daily_sessions')->nullable();
            $table->timestamps();
            $table->unique(['organization_id', 'academic_year', 'config_version', 'teacher_user_id'], 'teacher_timetable_limit_unique');
        });

        $this->createIfMissing('teacher_timetable_preferences', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('organization_id')->constrained()->cascadeOnDelete();
            $table->string('academic_year', 20);
            $table->unsignedInteger('config_version')->default(1);
            $table->foreignUlid('teacher_user_id')->constrained('users')->cascadeOnDelete();
            $table->foreignUlid('timetable_period_id')->constrained('timetable_periods')->cascadeOnDelete();
            $table->smallInteger('preference_score'); // -2 avoid, -1 dislike, 1 prefer, 2 strongly prefer
            $table->timestamps();
            $table->unique(['organization_id', 'academic_year', 'config_version', 'teacher_user_id', 'timetable_period_id'], 'teacher_timetable_pref_unique');
            $table->index(['organization_id', 'academic_year', 'config_version', 'teacher_user_id'], 'teacher_timetable_pref_lookup_idx');
        });

        $this->createIfMissing('teaching_assignments', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('organization_id')->constrained()->cascadeOnDelete();
            $table->string('academic_year', 20);
            $table->unsignedInteger('config_version')->default(1);
            $table->foreignUlid('classroom_id')->constrained('classrooms')->cascadeOnDelete();
            $table->foreignUlid('teacher_user_id')->constrained('users')->restrictOnDelete();
            $table->string('subject', 120);
            $table->unsignedTinyInteger('weekly_sessions');
            $table->unsignedTinyInteger('max_per_day')->default(1);
            $table->string('required_room_type', 80)->nullable();
            $table->unsignedTinyInteger('difficulty')->default(3);
            $table->boolean('active')->default(true);
            $table->timestamps();
            $table->index(['organization_id', 'academic_year', 'config_version', 'classroom_id', 'active'], 'teaching_assignment_class_idx');
            $table->index(['organization_id', 'academic_year', 'config_version', 'teacher_user_id', 'active'], 'teaching_assignment_teacher_idx');
        });

        $this->createIfMissing('timetable_runs', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('organization_id')->constrained()->cascadeOnDelete();
            $table->string('academic_year', 20);
            $table->unsignedInteger('config_version')->default(1);
            $table->foreignUlid('created_by')->constrained('users')->restrictOnDelete();
            $table->string('status', 20)->default('draft'); // draft, published, archived, infeasible
            $table->unsignedTinyInteger('scenario_number')->default(1);
            $table->string('scenario_label', 80)->nullable();
            $table->unsignedInteger('objective_score')->default(0);
            $table->unsignedInteger('solver_nodes')->default(0);
            $table->char('input_hash', 64);
            $table->json('diagnostics')->nullable();
            $table->timestamp('generated_at')->nullable();
            $table->timestamp('published_at')->nullable();
            $table->timestamps();
            $table->index(['organization_id', 'academic_year', 'config_version', 'status', 'created_at'], 'timetable_runs_current_idx');
        });

        $this->createIfMissing('timetable_entries', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('organization_id')->constrained()->cascadeOnDelete();
            $table->foreignUlid('timetable_run_id')->constrained('timetable_runs')->cascadeOnDelete();
            $table->foreignUlid('teaching_assignment_id')->constrained('teaching_assignments')->restrictOnDelete();
            $table->foreignUlid('classroom_id')->constrained('classrooms')->cascadeOnDelete();
            $table->foreignUlid('teacher_user_id')->constrained('users')->restrictOnDelete();
            $table->foreignUlid('timetable_period_id')->constrained('timetable_periods')->restrictOnDelete();
            $table->foreignUlid('room_id')->nullable()->constrained('timetable_rooms')->nullOnDelete();
            $table->unsignedTinyInteger('session_number');
            $table->timestamps();
            $table->unique(['timetable_run_id', 'teaching_assignment_id', 'session_number'], 'timetable_entry_session_unique');
            $table->unique(['timetable_run_id', 'classroom_id', 'timetable_period_id'], 'timetable_class_slot_unique');
            $table->unique(['timetable_run_id', 'teacher_user_id', 'timetable_period_id'], 'timetable_teacher_slot_unique');
            $table->unique(['timetable_run_id', 'room_id', 'timetable_period_id'], 'timetable_room_slot_unique');
            $table->index(['organization_id', 'timetable_run_id', 'teacher_user_id'], 'tt_entries_org_run_teacher_idx');
            $table->index(['organization_id', 'timetable_run_id', 'classroom_id'], 'tt_entries_org_run_class_idx');
        });

        // Consolidated from 2026_12_18_000004_create_attendance_tables.
        $this->createIfMissing('attendance_sessions', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('organization_id')->constrained()->cascadeOnDelete();
            $table->foreignUlid('classroom_id')->constrained('classrooms')->cascadeOnDelete();
            $table->string('academic_year', 20);
            $table->date('attendance_date');
            $table->unsignedTinyInteger('period_number')->default(0); // 0 = whole school day
            $table->string('period_label', 60)->nullable();
            $table->string('status', 20)->default('draft'); // draft, submitted
            $table->foreignUlid('created_by')->constrained('users')->restrictOnDelete();
            $table->foreignUlid('submitted_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('submitted_at')->nullable();
            $table->text('correction_reason')->nullable();
            $table->timestamps();
            $table->unique(
                ['organization_id', 'classroom_id', 'academic_year', 'attendance_date', 'period_number'],
                'attendance_session_identity_unique',
            );
            $table->index(['organization_id', 'attendance_date', 'status'], 'attendance_org_date_status_idx');
            $table->index(['organization_id', 'classroom_id', 'academic_year', 'attendance_date'], 'attendance_class_date_idx');
        });

        $this->createIfMissing('attendance_status_definitions', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('organization_id')->constrained()->cascadeOnDelete();
            $table->string('code', 40);
            $table->string('label', 80);
            $table->string('classification', 16);
            $table->boolean('counts_as_opportunity');
            $table->date('effective_from');
            $table->date('effective_until')->nullable();
            $table->string('status', 16)->default('active');
            $table->foreignUlid('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignUlid('retired_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('retired_at')->nullable();
            $table->timestamps();
            $table->unique(['organization_id', 'code'], 'attendance_status_org_code_unique');
            $table->index(['organization_id', 'status', 'effective_from', 'effective_until'], 'attendance_status_active_dates_idx');
        });

        $this->createIfMissing('attendance_records', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('organization_id')->constrained()->cascadeOnDelete();
            $table->foreignUlid('attendance_session_id')->constrained('attendance_sessions')->cascadeOnDelete();
            $table->foreignUlid('student_id')->constrained('students')->cascadeOnDelete();
            $table->string('status', 40)->default('unmarked'); // built-ins plus immutable, tenant-defined custom codes
            $table->string('reason', 250)->nullable();
            $table->foreignUlid('marked_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->unique(['attendance_session_id', 'student_id'], 'attendance_record_student_unique');
            $table->index(['organization_id', 'student_id', 'status'], 'attendance_student_status_idx');
            $table->index(['organization_id', 'attendance_session_id'], 'attendance_record_session_idx');
        });

        // Consolidated from 2026_12_18_000005_create_library_tables.
        $this->createIfMissing('library_books', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('organization_id')->constrained()->cascadeOnDelete();
            $table->string('title', 240);
            $table->string('author', 180)->nullable();
            $table->string('publisher', 180)->nullable();
            $table->string('isbn', 24)->nullable();
            $table->string('subject', 120)->nullable();
            $table->string('grade_level', 60)->nullable();
            $table->string('language', 40)->nullable();
            $table->string('description', 1500)->nullable();
            $table->string('status', 20)->default('active');
            $table->foreignUlid('created_by')->constrained('users')->restrictOnDelete();
            $table->timestamps();
            $table->unique(['organization_id', 'isbn'], 'library_book_org_isbn_unique');
            $table->index(['organization_id', 'status', 'title'], 'library_book_org_status_title_idx');
        });

        $this->createIfMissing('library_copies', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('organization_id')->constrained()->cascadeOnDelete();
            $table->foreignUlid('book_id')->constrained('library_books')->cascadeOnDelete();
            $table->string('barcode', 80);
            $table->string('status', 20)->default('available');
            $table->timestamps();
            $table->unique(['organization_id', 'barcode'], 'library_copy_org_barcode_unique');
            $table->index(['organization_id', 'book_id', 'status'], 'library_copy_org_book_status_idx');
        });

        $this->createIfMissing('library_loans', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('organization_id')->constrained()->cascadeOnDelete();
            $table->foreignUlid('book_copy_id')->constrained('library_copies')->restrictOnDelete();
            $table->foreignUlid('student_id')->constrained('students')->restrictOnDelete();
            $table->foreignUlid('issued_by')->constrained('users')->restrictOnDelete();
            $table->foreignUlid('received_by')->nullable()->constrained('users')->nullOnDelete();
            $table->date('issued_on');
            $table->date('due_on');
            $table->date('returned_on')->nullable();
            $table->unsignedSmallInteger('renewal_count')->default(0);
            $table->string('status', 20)->default('open');
            $table->timestamps();
            $table->index(['organization_id', 'status', 'due_on'], 'library_loan_org_status_due_idx');
            $table->index(['organization_id', 'student_id', 'status'], 'library_loan_org_student_status_idx');
            $table->index(['organization_id', 'book_copy_id', 'status'], 'library_loan_org_copy_status_idx');
        });

        // Consolidated from 2026_12_18_000006_create_transport_tables.
        $this->createIfMissing('transport_vehicles', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('organization_id')->constrained()->cascadeOnDelete();
            $table->string('label', 100);
            $table->string('registration_number', 32);
            $table->unsignedSmallInteger('capacity')->nullable();
            $table->string('status', 20)->default('active');
            $table->timestamps();
            $table->unique(['organization_id', 'registration_number'], 'transport_vehicle_org_registration_unique');
            $table->index(['organization_id', 'status'], 'transport_vehicle_org_status_idx');
        });

        $this->createIfMissing('transport_routes', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('organization_id')->constrained()->cascadeOnDelete();
            $table->string('route_name', 120);
            $table->string('direction', 24);
            $table->foreignUlid('vehicle_id')->nullable()->constrained('transport_vehicles')->nullOnDelete();
            $table->foreignUlid('driver_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('status', 20)->default('active');
            $table->timestamps();
            $table->index(['organization_id', 'status', 'direction'], 'transport_route_org_status_idx');
            $table->index(['organization_id', 'driver_user_id', 'status'], 'transport_route_driver_idx');
        });

        $this->createIfMissing('transport_stops', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('organization_id')->constrained()->cascadeOnDelete();
            $table->foreignUlid('route_id')->constrained('transport_routes')->cascadeOnDelete();
            $table->string('stop_name', 120);
            $table->unsignedTinyInteger('sequence');
            $table->time('planned_time')->nullable();
            $table->string('status', 20)->default('active');
            $table->timestamps();
            $table->unique(['route_id', 'sequence'], 'transport_stop_route_sequence_unique');
            $table->index(['organization_id', 'route_id', 'status'], 'transport_stop_org_route_status_idx');
        });

        $this->createIfMissing('transport_assignments', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('organization_id')->constrained()->cascadeOnDelete();
            $table->foreignUlid('route_id')->constrained('transport_routes')->restrictOnDelete();
            $table->foreignUlid('stop_id')->constrained('transport_stops')->restrictOnDelete();
            $table->foreignUlid('student_id')->constrained('students')->restrictOnDelete();
            $table->date('starts_on');
            $table->date('ends_on')->nullable();
            $table->string('status', 20)->default('active');
            $table->foreignUlid('created_by')->constrained('users')->restrictOnDelete();
            $table->timestamps();
            $table->index(['organization_id', 'route_id', 'status', 'starts_on', 'ends_on'], 'transport_assignment_route_date_idx');
            $table->index(['organization_id', 'student_id', 'status'], 'transport_assignment_student_idx');
        });

        $this->createIfMissing('transport_roster_events', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('organization_id')->constrained()->cascadeOnDelete();
            $table->foreignUlid('assignment_id')->constrained('transport_assignments')->cascadeOnDelete();
            $table->date('service_date');
            $table->string('status', 20);
            $table->timestamp('recorded_at');
            $table->foreignUlid('recorded_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->unique(['assignment_id', 'service_date'], 'transport_roster_assignment_date_unique');
            $table->index(['organization_id', 'service_date', 'status'], 'transport_roster_org_date_status_idx');
        });

        // Consolidated from 2026_12_18_000007_create_grade_report_periods_table.
        $this->createIfMissing('grade_report_periods', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('organization_id')->constrained()->cascadeOnDelete();
            $table->string('academic_year', 20);
            $table->string('name', 100);
            $table->string('period_type', 20)->default('custom');
            $table->date('starts_on');
            $table->date('ends_on');
            $table->string('status', 20)->default('active');
            $table->string('regulation_profile', 120)->nullable();
            $table->string('regulation_version', 80)->nullable();
            $table->text('regulation_source')->nullable();
            $table->foreignUlid('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignUlid('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->unique(['organization_id', 'academic_year', 'name'], 'grade_report_period_identity');
            $table->index(['organization_id', 'academic_year', 'status', 'starts_on'], 'grade_report_period_lookup');
        });

        // Consolidated from 2026_12_18_000008_create_attendance_repeated_absence_policies_table.
        $this->createIfMissing('attendance_repeated_absence_policies', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('organization_id')->unique()->constrained()->cascadeOnDelete();
            $table->boolean('enabled')->default(false);
            $table->unsignedSmallInteger('lookback_days')->default(30);
            $table->unsignedSmallInteger('threshold')->default(3);
            // Percentage/escalation fields consolidated from 2026_12_18_000019_extend_absence_policy_for_percentages_and_escalation.
            $table->string('threshold_mode', 16)->default('count');
            $table->decimal('percentage_threshold', 5, 2)->nullable();
            $table->string('measurement_unit', 12)->default('days');
            $table->string('scope_mode', 16)->default('classroom');
            $table->boolean('count_excused')->default(false);
            $table->boolean('count_late')->default(true);
            $table->decimal('late_weight', 4, 2)->default(0.50);
            $table->string('follow_up_action', 24)->default('report_only');
            $table->unsignedSmallInteger('cooldown_days')->default(7);
            $table->json('escalation_rules')->nullable();
            $table->foreignUlid('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->index(['organization_id', 'enabled'], 'attendance_repeated_policy_enabled_idx');
        });

        // Consolidated from 2026_12_18_000009_create_attendance_repeated_absence_events_table.
        $this->createIfMissing('attendance_repeated_absence_events', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('organization_id')->constrained()->cascadeOnDelete();
            $table->foreignUlid('policy_id')->constrained('attendance_repeated_absence_policies')->cascadeOnDelete();
            $table->foreignUlid('student_id')->constrained()->cascadeOnDelete();
            $table->string('scope_key', 120);
            $table->string('status', 20)->default('threshold_met');
            $table->unsignedSmallInteger('absent_count')->default(0);
            $table->unsignedSmallInteger('late_count')->default(0);
            $table->unsignedSmallInteger('excused_count')->default(0);
            $table->decimal('weighted_total', 8, 2)->default(0);
            $table->string('last_action', 24)->default('report_only');
            $table->unsignedTinyInteger('last_escalation_level')->default(0);
            $table->timestamp('last_evaluated_at')->nullable();
            $table->timestamp('last_action_at')->nullable();
            $table->timestamps();
            $table->unique(['organization_id', 'policy_id', 'student_id', 'scope_key'], 'attendance_repeated_event_identity');
            $table->index(['organization_id', 'status', 'last_evaluated_at'], 'attendance_repeated_event_lookup');
        });

        // Consolidated from 2026_12_18_000010_create_discipline_records_and_visibility_policies.
        $this->createIfMissing('discipline_visibility_policies', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('organization_id')->unique()->constrained()->cascadeOnDelete();
            $table->json('role_visibility');
            $table->json('field_visibility')->nullable();
            $table->json('role_categories')->nullable();
            $table->foreignUlid('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });

        $this->createIfMissing('disciplinary_records', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('organization_id')->constrained()->cascadeOnDelete();
            $table->foreignUlid('student_id')->constrained()->restrictOnDelete();
            $table->foreignUlid('classroom_id')->nullable()->constrained('classrooms')->nullOnDelete();
            $table->date('incident_date');
            $table->string('category', 60);
            $table->string('summary', 180);
            $table->text('details');
            $table->text('action_taken')->nullable();
            $table->string('status', 20)->default('open');
            $table->date('follow_up_on')->nullable();
            $table->timestamp('archived_at')->nullable();
            $table->foreignUlid('archived_by')->nullable()->constrained('users')->nullOnDelete();
            $table->text('archive_reason')->nullable();
            $table->foreignUlid('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignUlid('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->index(['organization_id', 'student_id', 'incident_date'], 'discipline_student_timeline_idx');
            $table->index(['organization_id', 'classroom_id', 'incident_date'], 'discipline_class_timeline_idx');
            $table->index(['organization_id', 'status', 'follow_up_on'], 'discipline_followup_idx');
        });

        // Consolidated from 2026_12_18_000011_create_versioned_gradebook_tables.
        $this->createIfMissing('grading_policy_profiles', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('organization_id')->constrained()->cascadeOnDelete();
            $table->string('academic_year', 20);
            $table->string('policy_code', 60);
            $table->unsignedSmallInteger('version');
            $table->string('name', 120);
            $table->string('school_level', 40);
            $table->string('grade', 40);
            $table->string('academic_track', 80)->default('general');
            $table->string('subject_type', 60)->default('standard');
            $table->json('components');
            $table->decimal('score_scale', 7, 2);
            $table->unsignedTinyInteger('precision_digits')->default(2);
            $table->decimal('rounding_increment', 6, 3)->default(0.01);
            $table->string('rounding_mode', 16)->default('half_up');
            $table->decimal('passing_threshold', 7, 2)->nullable();
            $table->string('status', 20)->default('active');
            $table->string('profile_origin', 24)->default('school_override');
            $table->string('verification_status', 24)->default('local_override');
            $table->date('valid_from')->nullable();
            $table->date('valid_until')->nullable();
            $table->json('subject_catalog')->nullable();
            $table->string('regulation_reference', 160)->nullable();
            $table->string('regulation_version', 100)->nullable();
            $table->text('regulation_source')->nullable();
            $table->char('source_document_sha256', 64)->nullable();
            $table->string('source_document_path', 500)->nullable();
            $table->string('source_document_name', 180)->nullable();
            $table->string('source_document_mime', 100)->nullable();
            $table->unsignedInteger('source_document_size')->nullable();
            $table->text('verification_note')->nullable();
            $table->text('rejection_reason')->nullable();
            $table->foreignUlid('verified_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('verified_at')->nullable();
            $table->foreignUlid('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->unique(['organization_id', 'academic_year', 'policy_code', 'version'], 'grading_policy_version_unique');
            $table->index(['organization_id', 'academic_year', 'school_level', 'grade', 'academic_track', 'subject_type', 'status'], 'grading_policy_lookup_idx');
        });

        $this->createIfMissing('grade_assessments', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('organization_id')->constrained()->cascadeOnDelete();
            $table->foreignUlid('classroom_id')->constrained('classrooms')->restrictOnDelete();
            $table->foreignUlid('report_period_id')->constrained('grade_report_periods')->restrictOnDelete();
            $table->foreignUlid('policy_profile_id')->constrained('grading_policy_profiles')->restrictOnDelete();
            $table->string('subject_code', 60);
            $table->string('subject_name', 120);
            $table->string('component_code', 60);
            $table->string('title', 160);
            $table->decimal('maximum_score', 7, 2);
            $table->string('status', 20)->default('draft');
            $table->unsignedInteger('revision')->default(1);
            $table->foreignUlid('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignUlid('submitted_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('submitted_at')->nullable();
            $table->foreignUlid('published_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('published_at')->nullable();
            $table->timestamps();
            $table->index(['organization_id', 'classroom_id', 'report_period_id', 'subject_code'], 'grade_assessment_lookup_idx');
            $table->index(['organization_id', 'status', 'updated_at'], 'grade_assessment_status_idx');
        });

        $this->createIfMissing('grade_entries', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('organization_id')->constrained()->cascadeOnDelete();
            $table->foreignUlid('assessment_id')->constrained('grade_assessments')->cascadeOnDelete();
            $table->foreignUlid('student_id')->constrained()->restrictOnDelete();
            $table->decimal('score', 7, 2)->nullable();
            $table->string('mark_status', 20)->default('scored');
            $table->text('teacher_note')->nullable();
            $table->foreignUlid('entered_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->unique(['assessment_id', 'student_id'], 'grade_entry_student_unique');
            $table->index(['organization_id', 'student_id', 'assessment_id'], 'grade_entry_lookup_idx');
        });

        // Consolidated from 2026_12_18_000012_create_grade_report_snapshots_table.
        $this->createIfMissing('grade_report_snapshots', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('organization_id')->constrained()->cascadeOnDelete();
            $table->foreignUlid('classroom_id')->constrained('classrooms')->restrictOnDelete();
            $table->foreignUlid('report_period_id')->constrained('grade_report_periods')->restrictOnDelete();
            $table->string('subject_code', 60);
            $table->unsignedSmallInteger('version');
            $table->json('source_assessment_revisions');
            $table->json('report_payload');
            $table->string('status', 20)->default('published');
            $table->foreignUlid('published_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('published_at');
            $table->timestamps();
            $table->unique(['organization_id', 'classroom_id', 'report_period_id', 'subject_code', 'version'], 'grade_report_snapshot_version_unique');
            $table->index(['organization_id', 'classroom_id', 'report_period_id', 'subject_code', 'published_at'], 'grade_report_snapshot_lookup_idx');
        });

        // Consolidated from 2026_12_18_000013_create_grade_report_snapshot_reviews_table.
        $this->createIfMissing('grade_report_snapshot_reviews', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('organization_id')->constrained()->cascadeOnDelete();
            $table->foreignUlid('snapshot_id')->constrained('grade_report_snapshots')->cascadeOnDelete();
            $table->foreignUlid('reviewer_id')->constrained('users')->restrictOnDelete();
            $table->string('decision', 20);
            $table->string('reason', 500)->nullable();
            $table->timestamp('reviewed_at');
            $table->timestamps();
            $table->unique('snapshot_id', 'grade_report_snapshot_review_once');
            $table->index(['organization_id', 'decision', 'reviewed_at'], 'grade_report_snapshot_review_queue');
        });

        // Consolidated from 2026_12_18_000014_create_disciplinary_appeals_table.
        $this->createIfMissing('disciplinary_appeals', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('organization_id')->constrained()->cascadeOnDelete();
            $table->foreignUlid('record_id')->constrained('disciplinary_records')->cascadeOnDelete();
            $table->foreignUlid('appellant_id')->constrained('users')->restrictOnDelete();
            $table->text('reason');
            $table->string('status', 20)->default('pending');
            $table->text('resolution')->nullable();
            $table->foreignUlid('resolved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('resolved_at')->nullable();
            $table->timestamps();
            $table->unique(['record_id', 'appellant_id'], 'discipline_appeal_one_per_actor');
            $table->index(['organization_id', 'status', 'created_at'], 'discipline_appeal_queue_idx');
            $table->index(['organization_id', 'appellant_id', 'created_at'], 'discipline_appeal_actor_idx');
        });

        // Consolidated from 2026_12_18_000015_create_nutrition_menus_and_orders.
        $this->createIfMissing('nutrition_menus', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('organization_id')->constrained()->cascadeOnDelete();
            $table->string('title', 180);
            $table->text('description')->nullable();
            $table->timestamp('service_at');
            $table->timestamp('order_closes_at');
            $table->unsignedInteger('capacity')->nullable();
            $table->string('status', 20)->default('draft');
            $table->foreignUlid('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->index(['organization_id', 'status', 'service_at'], 'nutrition_menu_schedule_idx');
            $table->index(['organization_id', 'order_closes_at'], 'nutrition_menu_cutoff_idx');
        });

        $this->createIfMissing('nutrition_orders', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('organization_id')->constrained()->cascadeOnDelete();
            $table->foreignUlid('menu_id')->constrained('nutrition_menus')->restrictOnDelete();
            $table->foreignUlid('student_id')->constrained()->restrictOnDelete();
            $table->foreignUlid('placed_by')->constrained('users')->restrictOnDelete();
            $table->string('status', 20)->default('reserved');
            $table->foreignUlid('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->unique(['menu_id', 'student_id'], 'nutrition_menu_student_unique');
            $table->index(['organization_id', 'status', 'created_at'], 'nutrition_order_queue_idx');
            $table->index(['organization_id', 'student_id', 'created_at'], 'nutrition_order_student_idx');
        });

        // Consolidated from 2026_12_18_000016_create_attendance_followup_workflow.
        $this->createIfMissing('attendance_repeated_absence_followups', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('organization_id')->constrained()->cascadeOnDelete();
            $table->foreignUlid('policy_id')->constrained('attendance_repeated_absence_policies')->cascadeOnDelete();
            $table->foreignUlid('student_id')->constrained()->cascadeOnDelete();
            $table->foreignUlid('source_event_id')->nullable()->constrained('attendance_repeated_absence_events')->nullOnDelete();
            $table->foreignUlid('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignUlid('assigned_to_membership_id')->nullable()->constrained('organization_memberships', 'id', 'abs_followup_assignee_fk')->nullOnDelete();
            $table->foreignUlid('acknowledged_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('status', 20)->default('open');
            $table->string('contact_method', 20)->nullable();
            $table->longText('contact_result')->nullable();
            $table->longText('context_note')->nullable();
            $table->timestamp('acknowledged_at')->nullable();
            $table->timestamp('last_contacted_at')->nullable();
            $table->timestamp('closed_at')->nullable();
            $table->timestamps();
            $table->index(['organization_id', 'status', 'updated_at'], 'attendance_followup_queue_idx');
            $table->index(['organization_id', 'student_id', 'created_at'], 'attendance_followup_student_idx');
        });

        $this->createIfMissing('attendance_repeated_absence_followup_actions', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('organization_id')->constrained('organizations', 'id', 'abs_followup_action_org_fk')->cascadeOnDelete();
            $table->foreignUlid('followup_id')->constrained('attendance_repeated_absence_followups')->cascadeOnDelete();
            $table->foreignUlid('actor_user_id')->nullable()->constrained('users', 'id', 'abs_followup_action_actor_fk')->nullOnDelete();
            $table->foreignUlid('assigned_to_membership_id')->nullable()->constrained('organization_memberships', 'id', 'abs_followup_action_assignee_fk')->nullOnDelete();
            $table->string('action_key', 24);
            $table->string('from_status', 20)->nullable();
            $table->string('to_status', 20)->nullable();
            $table->string('contact_method', 20)->nullable();
            $table->longText('encrypted_detail')->nullable();
            $table->timestamp('created_at')->useCurrent();
            $table->index(['organization_id', 'followup_id', 'created_at'], 'attendance_followup_history_idx');
        });

        $this->createIfMissing('sensitive_retention_policies', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('organization_id')->constrained()->cascadeOnDelete();
            $table->string('category', 40); // contact_followup, disciplinary
            $table->unsignedInteger('retention_days');
            $table->string('retention_anchor', 32);
            $table->string('status', 20)->default('pending');
            $table->foreignUlid('proposed_by')->constrained('users')->restrictOnDelete();
            $table->foreignUlid('decided_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('decided_at')->nullable();
            $table->text('proposal_note');
            $table->text('decision_note')->nullable();
            $table->timestamps();
            $table->index(['organization_id', 'category', 'status'], 'sensitive_retention_policy_status_idx');
        });
        $this->createIfMissing('sensitive_retention_holds', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('organization_id')->constrained()->cascadeOnDelete();
            $table->string('category', 40);
            $table->ulid('record_id');
            $table->text('reason');
            $table->foreignUlid('placed_by')->constrained('users')->restrictOnDelete();
            $table->timestamp('placed_at');
            $table->foreignUlid('released_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('released_at')->nullable();
            $table->text('release_reason')->nullable();
            $table->timestamps();
            $table->index(['organization_id', 'category', 'record_id', 'released_at'], 'sensitive_hold_record_idx');
        });

        // Consolidated from 2026_12_18_000018_create_organization_retention_policies.
        $this->createIfMissing('organization_retention_policies', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('organization_id')->unique()->constrained()->cascadeOnDelete();
            $table->unsignedSmallInteger('family_documents_days')->nullable();
            $table->unsignedSmallInteger('deleted_messages_days')->nullable();
            $table->boolean('approved_for_permanent_deletion')->default(false);
            $table->foreignUlid('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('approved_at')->nullable();
            $table->timestamps();
        });

    }

    public function down(): void
    {
        if (Schema::hasTable('lms_migration_modes')) {
            $mode = DB::table('lms_migration_modes')->where('migration_name', 'create_lms_schema')->value('mode');
            if ($mode === 'legacy_upgrade') {
                throw new RuntimeException(
                    'The Schoolyar legacy-schema adoption is irreversible through migration rollback. Restore the pre-upgrade backup instead.',
                );
            }
        }

        // Revert consolidated migration 2026_12_18_000018_create_organization_retention_policies.
        Schema::dropIfExists('sensitive_retention_holds');
        Schema::dropIfExists('sensitive_retention_policies');
        Schema::dropIfExists('organization_retention_policies');

        // Revert consolidated migration 2026_12_18_000016_create_attendance_followup_workflow.
        Schema::dropIfExists('attendance_repeated_absence_followup_actions');
        Schema::dropIfExists('attendance_repeated_absence_followups');

        // Revert consolidated migration 2026_12_18_000015_create_nutrition_menus_and_orders.
        Schema::dropIfExists('nutrition_orders');
        Schema::dropIfExists('nutrition_menus');

        // Revert consolidated migration 2026_12_18_000014_create_disciplinary_appeals_table.
        Schema::dropIfExists('disciplinary_appeals');

        // Revert consolidated migration 2026_12_18_000013_create_grade_report_snapshot_reviews_table.
        Schema::dropIfExists('grade_report_snapshot_reviews');

        // Revert consolidated migration 2026_12_18_000012_create_grade_report_snapshots_table.
        Schema::dropIfExists('grade_report_snapshots');

        // Revert consolidated migration 2026_12_18_000011_create_versioned_gradebook_tables.
        Schema::dropIfExists('grade_entries');
        Schema::dropIfExists('grade_assessments');
        Schema::dropIfExists('grading_policy_profiles');

        // Revert consolidated migration 2026_12_18_000010_create_discipline_records_and_visibility_policies.
        Schema::dropIfExists('disciplinary_records');
        Schema::dropIfExists('discipline_visibility_policies');

        // Revert consolidated migration 2026_12_18_000009_create_attendance_repeated_absence_events_table.
        Schema::dropIfExists('attendance_repeated_absence_events');

        // Revert consolidated migration 2026_12_18_000008_create_attendance_repeated_absence_policies_table.
        Schema::dropIfExists('attendance_repeated_absence_policies');

        // Revert consolidated migration 2026_12_18_000007_create_grade_report_periods_table.
        Schema::dropIfExists('grade_report_periods');

        // Revert consolidated migration 2026_12_18_000006_create_transport_tables.
        Schema::dropIfExists('transport_roster_events');
        Schema::dropIfExists('transport_assignments');
        Schema::dropIfExists('transport_stops');
        Schema::dropIfExists('transport_routes');
        Schema::dropIfExists('transport_vehicles');

        // Revert consolidated migration 2026_12_18_000005_create_library_tables.
        Schema::dropIfExists('library_loans');
        Schema::dropIfExists('library_copies');
        Schema::dropIfExists('library_books');

        // Revert consolidated migration 2026_12_18_000004_create_attendance_tables.
        Schema::dropIfExists('attendance_records');
        Schema::dropIfExists('attendance_status_definitions');
        Schema::dropIfExists('attendance_sessions');

        // Revert consolidated migration 2026_12_18_000003_create_timetabling_tables.
        Schema::dropIfExists('timetable_entries');
        Schema::dropIfExists('timetable_runs');
        Schema::dropIfExists('teaching_assignments');
        Schema::dropIfExists('teacher_availabilities');
        Schema::dropIfExists('teacher_timetable_preferences');
        Schema::dropIfExists('teacher_timetable_limits');
        Schema::dropIfExists('classroom_timetable_rooms');
        Schema::dropIfExists('timetable_rooms');
        Schema::dropIfExists('timetable_periods');

        // Revert consolidated migration 2026_12_18_000002_create_exam_question_assets_table.
        Schema::dropIfExists('exam_question_assets');

        // Remove the original core LMS schema.
        foreach ([
            'lms_cache_locks', 'lms_cache', 'lms_sessions', 'failed_jobs', 'job_batches', 'jobs',
            'attachment_prune_queue', 'message_reports', 'family_change_requests', 'family_appeals', 'family_documents',
            'attachments', 'course_revisions', 'assignment_submissions', 'course_assignments', 'lesson_progress',
            'course_enrollments', 'course_lessons', 'courses', 'password_reset_audits', 'bot_link_tokens', 'otp_challenges',
            'audit_chain_heads', 'audit_events', 'exam_answers', 'exam_attempts', 'exam_questions', 'exams',
            'payments', 'invoices', 'announcements', 'reminders', 'notes', 'messages', 'conversation_members',
            'conversations', 'notification_deliveries', 'lms_notifications', 'notification_rules', 'bot_connections',
            'organization_integrations', 'student_enrollments', 'classroom_teachers', 'classrooms', 'students',
            'family_guardians', 'families', 'organization_memberships', 'personal_access_tokens', 'users', 'organizations',
        ] as $table) {
            Schema::dropIfExists($table);
        }
        Schema::dropIfExists('lms_migration_modes');
    }
};
