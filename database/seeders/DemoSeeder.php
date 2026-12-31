<?php

namespace Database\Seeders;

use App\Models\OrganizationIntegration;
use App\Services\DemoEnvironmentGuard;
use App\Services\IdentityHasher;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use RuntimeException;

class DemoSeeder extends Seeder
{
    public function run(DemoEnvironmentGuard $guard): void
    {
        $guard->assertDemoDatabase();

        $slug = (string) config('demo.organization_slug');
        if (DB::table('organizations')->where('slug', $slug)->exists()) {
            throw new RuntimeException('The demo organization already exists. Use the guarded demo reset command instead of seeding over existing data.');
        }

        DB::transaction(function (): void {
            $this->seedWorkspace();
        }, 3);
    }

    private function seedWorkspace(): void
    {
        $now = now();
        $orgId = $this->id();
        $slug = (string) config('demo.organization_slug');
        $organization = $this->insert('organizations', [
            'id' => $orgId,
            'name' => 'دبیرستان نمونهٔ دانا',
            'slug' => $slug,
            'type' => 'school',
            'domain' => config('demo.domain'),
            'branding' => json_encode([
                'app_name' => 'دبیرستان دانا', 'tagline' => 'دموی تعاملی مدرسه‌یار',
                'primary_color' => '#2358a8', 'accent_color' => '#14a38b', 'font_family' => 'Vazirmatn',
            ], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
            'settings' => json_encode(['demo' => true, 'demo_fixture_version' => 1], JSON_THROW_ON_ERROR),
            'status' => 'active',
        ]);
        foreach (['sms_kavenegar', 'sms_melipayamak', 'bot_telegram', 'bot_bale', 'payment_zibal', 'payment_zarinpal'] as $provider) {
            OrganizationIntegration::query()->create([
                'id' => $this->id(), 'organization_id' => $orgId, 'provider' => $provider,
                'credentials' => [], 'settings' => [], 'enabled' => false, 'last_test_status' => 'demo_not_configured',
            ]);
        }

        $accounts = [];
        foreach (config('demo.accounts', []) as $account) {
            $accounts[$account['role']] = $this->createUser($account['id'], $account['name'], $account['role'] === 'platform_admin');
        }
        DB::table('organizations')->where('id', $orgId)->update([
            'settings' => json_encode(['demo' => true, 'demo_fixture_version' => 1, 'demo_user_ids' => $accounts], JSON_THROW_ON_ERROR),
            'updated_at' => $now,
        ]);

        foreach (['organization_admin', 'school_manager', 'teacher', 'staff', 'finance', 'guardian'] as $role) {
            $this->insert('organization_memberships', [
                'id' => $this->id(), 'organization_id' => $orgId, 'user_id' => $accounts[$role],
                'role_key' => $role, 'permissions' => json_encode([], JSON_THROW_ON_ERROR),
                'scope' => json_encode([], JSON_THROW_ON_ERROR), 'status' => 'active',
            ]);
        }

        $classroom = $this->id();
        $this->insert('classrooms', [
            'id' => $classroom, 'organization_id' => $orgId, 'academic_year' => '1405-1406',
            'grade' => 'grade-7', 'field_of_study' => '', 'section_name' => 'هفتم الف', 'status' => 'active',
        ]);
        DB::table('classroom_teachers')->insert([
            'classroom_id' => $classroom, 'user_id' => $accounts['teacher'], 'created_at' => $now, 'updated_at' => $now,
        ]);

        $periods = [];
        foreach ([
            ['day' => 0, 'number' => 1, 'start' => '08:00:00', 'end' => '08:45:00', 'label' => 'شنبه · زنگ اول'],
            ['day' => 0, 'number' => 2, 'start' => '09:00:00', 'end' => '09:45:00', 'label' => 'شنبه · زنگ دوم'],
            ['day' => 1, 'number' => 1, 'start' => '08:00:00', 'end' => '08:45:00', 'label' => 'یکشنبه · زنگ اول'],
        ] as $periodData) {
            $periodId = $this->id();
            $periods[] = $periodId;
            $this->insert('timetable_periods', [
                'id' => $periodId, 'organization_id' => $orgId, 'academic_year' => '1405-1406',
                'config_version' => 1, 'day_of_week' => $periodData['day'], 'period_number' => $periodData['number'],
                'label' => $periodData['label'], 'starts_at' => $periodData['start'], 'ends_at' => $periodData['end'],
                'is_teaching' => true,
            ]);
        }
        $room = $this->id();
        $this->insert('timetable_rooms', [
            'id' => $room, 'organization_id' => $orgId, 'academic_year' => '1405-1406',
            'config_version' => 1, 'name' => 'کلاس ۷۰۱', 'room_type' => 'standard', 'capacity' => 32, 'active' => true,
        ]);
        $this->insert('classroom_timetable_rooms', [
            'id' => $this->id(), 'organization_id' => $orgId, 'academic_year' => '1405-1406',
            'config_version' => 1, 'classroom_id' => $classroom, 'room_id' => $room,
        ]);
        foreach ($periods as $periodId) {
            $this->insert('teacher_availabilities', [
                'id' => $this->id(), 'organization_id' => $orgId, 'academic_year' => '1405-1406',
                'config_version' => 1, 'teacher_user_id' => $accounts['teacher'], 'timetable_period_id' => $periodId,
            ]);
        }
        $this->insert('teacher_timetable_limits', [
            'id' => $this->id(), 'organization_id' => $orgId, 'academic_year' => '1405-1406',
            'config_version' => 1, 'teacher_user_id' => $accounts['teacher'], 'max_weekly_sessions' => 18, 'max_daily_sessions' => 5,
        ]);
        $mathAssignment = $this->id();
        $scienceAssignment = $this->id();
        foreach ([
            [$mathAssignment, 'ریاضی', 2], [$scienceAssignment, 'علوم', 1],
        ] as [$assignmentId, $subject, $sessions]) {
            $this->insert('teaching_assignments', [
                'id' => $assignmentId, 'organization_id' => $orgId, 'academic_year' => '1405-1406',
                'config_version' => 1, 'classroom_id' => $classroom, 'teacher_user_id' => $accounts['teacher'],
                'subject' => $subject, 'weekly_sessions' => $sessions, 'max_per_day' => 2,
                'required_room_type' => 'standard', 'difficulty' => 2, 'active' => true,
            ]);
        }
        $run = $this->id();
        $this->insert('timetable_runs', [
            'id' => $run, 'organization_id' => $orgId, 'academic_year' => '1405-1406', 'config_version' => 1,
            'created_by' => $accounts['school_manager'], 'status' => 'published', 'scenario_number' => 1,
            'scenario_label' => 'برنامهٔ نمونهٔ هفتم الف', 'objective_score' => 100, 'solver_nodes' => 1,
            'input_hash' => hash('sha256', 'synthetic-schoolyar-demo-timetable-v1'),
            'diagnostics' => json_encode(['demo_fixture' => true], JSON_THROW_ON_ERROR),
            'generated_at' => $now, 'published_at' => $now,
        ]);
        foreach ([[$mathAssignment, $periods[0], 1], [$mathAssignment, $periods[1], 2], [$scienceAssignment, $periods[2], 1]] as [$assignmentId, $periodId, $sessionNumber]) {
            $this->insert('timetable_entries', [
                'id' => $this->id(), 'organization_id' => $orgId, 'timetable_run_id' => $run,
                'teaching_assignment_id' => $assignmentId, 'classroom_id' => $classroom,
                'teacher_user_id' => $accounts['teacher'], 'timetable_period_id' => $periodId, 'room_id' => $room,
                'session_number' => $sessionNumber,
            ]);
        }

        $family = $this->id();
        $this->insert('families', [
            'id' => $family, 'title' => 'خانوادهٔ رضایی', 'created_by' => $accounts['school_manager'],
            'registration_status' => 'approved', 'reviewed_at' => $now, 'reviewed_by' => $accounts['school_manager'],
            'organization_id' => $orgId,
        ]);
        $this->insert('family_guardians', [
            'id' => $this->id(), 'family_id' => $family, 'user_id' => $accounts['guardian'],
            'name' => 'والد نمونه', 'relationship' => 'parent', 'is_primary' => true,
            'can_reset_student_password' => true, 'can_pay' => true, 'can_view_financials' => true,
            'verification_status' => 'otp_verified', 'verified_at' => $now,
        ]);

        $students = [];
        foreach ([
            ['user' => 'student', 'first' => 'آرمان', 'last' => 'رضایی', 'number' => 'DEMO-1405-001'],
            ['user' => null, 'first' => 'نیکا', 'last' => 'رضایی', 'number' => 'DEMO-1405-002'],
            ['user' => null, 'first' => 'پارسا', 'last' => 'محمدی', 'number' => 'DEMO-1405-003'],
        ] as $studentData) {
            $studentId = $this->id();
            $students[] = $studentId;
            $this->insert('students', [
                'id' => $studentId, 'organization_id' => $orgId, 'family_id' => $studentData['user'] ? $family : null,
                'user_id' => $studentData['user'] ? $accounts[$studentData['user']] : null,
                'student_number' => $studentData['number'], 'first_name' => $studentData['first'], 'last_name' => $studentData['last'],
                'grade' => 'grade-7', 'gender' => 'unspecified', 'registration_status' => 'active',
                'approved_at' => $now, 'approved_by' => $accounts['school_manager'],
            ]);
            $this->insert('student_enrollments', [
                'id' => $this->id(), 'organization_id' => $orgId, 'student_id' => $studentId,
                'classroom_id' => $classroom, 'academic_year' => '1405-1406', 'grade' => 'grade-7',
                'class_name' => 'هفتم الف', 'status' => 'active', 'starts_on' => now()->startOfYear()->toDateString(),
            ]);
        }

        $course = $this->id();
        $this->insert('courses', [
            'id' => $course, 'organization_id' => $orgId, 'created_by' => $accounts['teacher'],
            'title' => 'ریاضی هفتم · فصل عددهای صحیح', 'description' => 'محتوای ساختگی برای آشنایی با درس‌ها و فعالیت‌های آموزشی.',
            'subject' => 'ریاضی', 'audience' => json_encode(['grade-7'], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
            'status' => 'published', 'published_at' => $now->copy()->subDay(),
        ]);
        $lesson = $this->id();
        $this->insert('course_lessons', [
            'id' => $lesson, 'course_id' => $course, 'title' => 'جمع و تفریق عددهای صحیح',
            'body' => 'برای جمع عددهای هم‌علامت، قدر مطلق‌ها را جمع و علامت را حفظ کنید. برای عددهای ناهم‌علامت، تفاضل قدر مطلق‌ها را بگیرید.',
            'content_type' => 'text', 'position' => 1, 'is_published' => true,
        ]);
        $assignment = $this->id();
        $this->insert('course_assignments', [
            'id' => $assignment, 'course_id' => $course, 'created_by' => $accounts['teacher'],
            'title' => 'تمرین جمع و تفریق', 'instructions' => 'سه نمونه سؤال با راه‌حل بنویسید.',
            'points' => 20, 'due_at' => $now->copy()->addDays(7), 'allow_late' => true,
            'status' => 'published', 'published_at' => $now,
        ]);
        $this->insert('assignment_submissions', [
            'id' => $this->id(), 'assignment_id' => $assignment, 'student_id' => $students[0],
            'body' => 'پاسخ نمونهٔ دانش‌آموز دمو؛ قابل ویرایش در محیط آزمایشی.',
            'submitted_at' => $now->copy()->subHours(3), 'score' => 18,
            'feedback' => 'راه‌حل روشن است؛ یک مثال دیگر هم اضافه کنید.',
            'graded_by' => $accounts['teacher'], 'graded_at' => $now,
        ]);

        $attendanceSession = $this->id();
        $this->insert('attendance_sessions', [
            'id' => $attendanceSession, 'organization_id' => $orgId, 'classroom_id' => $classroom,
            'academic_year' => '1405-1406', 'attendance_date' => $now->copy()->subDay()->toDateString(),
            'period_number' => 1, 'period_label' => 'زنگ اول', 'status' => 'final',
            'created_by' => $accounts['teacher'], 'submitted_by' => $accounts['teacher'], 'submitted_at' => $now,
        ]);
        foreach ($students as $index => $studentId) {
            $this->insert('attendance_records', [
                'id' => $this->id(), 'organization_id' => $orgId, 'attendance_session_id' => $attendanceSession,
                'student_id' => $studentId, 'status' => $index === 2 ? 'late' : 'present',
                'reason' => $index === 2 ? 'ورود پس از شروع کلاس' : null, 'marked_by' => $accounts['teacher'],
            ]);
        }

        $period = $this->id();
        $this->insert('grade_report_periods', [
            'id' => $period, 'organization_id' => $orgId, 'academic_year' => '1405-1406',
            'name' => 'نوبت اول', 'period_type' => 'semester', 'starts_on' => $now->copy()->subMonth()->toDateString(),
            'ends_on' => $now->copy()->addMonth()->toDateString(), 'status' => 'active',
            'created_by' => $accounts['school_manager'], 'updated_by' => $accounts['school_manager'],
        ]);
        $policy = $this->id();
        $this->insert('grading_policy_profiles', [
            'id' => $policy, 'organization_id' => $orgId, 'academic_year' => '1405-1406',
            'policy_code' => 'DEMO-G7-MATH', 'version' => 1, 'name' => 'شیوه‌نامهٔ نمونهٔ ریاضی',
            'school_level' => 'middle', 'grade' => 'grade-7', 'subject_type' => 'standard',
            'components' => json_encode([['code' => 'final', 'label' => 'ارزشیابی پایانی', 'weight' => 1]], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
            'score_scale' => 20, 'precision_digits' => 2, 'rounding_increment' => 0.01,
            'rounding_mode' => 'half_up', 'passing_threshold' => 10, 'status' => 'active',
            'profile_origin' => 'school_override', 'verification_status' => 'local_override', 'created_by' => $accounts['school_manager'],
        ]);
        $assessment = $this->id();
        $this->insert('grade_assessments', [
            'id' => $assessment, 'organization_id' => $orgId, 'classroom_id' => $classroom,
            'report_period_id' => $period, 'policy_profile_id' => $policy, 'subject_code' => 'MATH',
            'subject_name' => 'ریاضی', 'component_code' => 'final', 'title' => 'ارزشیابی فصل اول',
            'maximum_score' => 20, 'status' => 'published', 'revision' => 1,
            'created_by' => $accounts['teacher'], 'submitted_by' => $accounts['teacher'], 'submitted_at' => $now,
            'published_by' => $accounts['school_manager'], 'published_at' => $now,
        ]);
        $gradeRows = [];
        foreach ($students as $index => $studentId) {
            $score = [18.5, 16.0, 14.5][$index];
            $this->insert('grade_entries', [
                'id' => $this->id(), 'organization_id' => $orgId, 'assessment_id' => $assessment,
                'student_id' => $studentId, 'score' => $score, 'mark_status' => 'graded',
                'teacher_note' => 'بازخورد ساختگی دمو', 'entered_by' => $accounts['teacher'],
            ]);
            $gradeRows[] = ['student_id' => $studentId, 'student_name' => ['آرمان رضایی', 'نیکا رضایی', 'پارسا محمدی'][$index], 'student_number' => ['DEMO-1405-001', 'DEMO-1405-002', 'DEMO-1405-003'][$index], 'components' => ['final' => ['label' => 'ارزشیابی پایانی', 'weight' => 1, 'score' => $score]], 'calculated_score' => $score, 'pass_status' => true, 'missing_components' => []];
        }
        $this->insert('grade_report_snapshots', [
            'id' => $this->id(), 'organization_id' => $orgId, 'classroom_id' => $classroom,
            'report_period_id' => $period, 'subject_code' => 'MATH', 'version' => 1,
            'source_assessment_revisions' => json_encode([$assessment => 1], JSON_THROW_ON_ERROR),
            'report_payload' => json_encode(['status' => 'published', 'period' => 'نوبت اول', 'subject_code' => 'MATH', 'assessment_count' => 1, 'profile' => ['name' => 'شیوه‌نامهٔ نمونهٔ ریاضی', 'version' => 1], 'rows' => $gradeRows], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
            'status' => 'published', 'published_by' => $accounts['school_manager'], 'published_at' => $now,
        ]);

        $exam = $this->id();
        $this->insert('exams', [
            'id' => $exam, 'organization_id' => $orgId, 'created_by' => $accounts['teacher'],
            'title' => 'آزمون کوتاه ریاضی', 'instructions' => 'پاسخ نمونه برای مشاهدهٔ گردش کار آزمون.',
            'audience' => json_encode(['grade-7'], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
            'duration_seconds' => 1800, 'attempt_limit' => 2, 'allow_skip_unanswered' => true,
            'allow_answer_change' => true, 'allow_back_navigation' => true, 'published' => true,
            'status' => 'published', 'opens_at' => $now->copy()->subDay(), 'closes_at' => $now->copy()->addDays(7),
        ]);
        $question = $this->id();
        $this->insert('exam_questions', [
            'id' => $question, 'exam_id' => $exam, 'type' => 'single_choice',
            'prompt' => 'حاصل ۷ منهای ۱۲ کدام است؟',
            'options' => json_encode([['key' => 'A', 'text' => '-5'], ['key' => 'B', 'text' => '5'], ['key' => 'C', 'text' => '19']], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
            'answer_key' => json_encode('A', JSON_THROW_ON_ERROR), 'points' => 5, 'position' => 1,
        ]);
        $attempt = $this->id();
        $this->insert('exam_attempts', [
            'id' => $attempt, 'exam_id' => $exam, 'student_id' => $students[0], 'attempt_number' => 1,
            'started_at' => $now->copy()->subMinutes(20), 'deadline_at' => $now->copy()->addMinutes(10),
            'submitted_at' => $now->copy()->subMinutes(1), 'status' => 'submitted', 'score' => 5,
            'question_order' => json_encode([$question], JSON_THROW_ON_ERROR), 'current_question_index' => 0,
        ]);
        $this->insert('exam_answers', [
            'id' => $this->id(), 'attempt_id' => $attempt, 'question_id' => $question,
            'answer' => json_encode('A', JSON_THROW_ON_ERROR), 'saved_at' => $now,
            'points_awarded' => 5, 'feedback' => 'پاسخ درست است.',
        ]);

        $this->insert('announcements', [
            'id' => $this->id(), 'organization_id' => $orgId, 'author_id' => $accounts['school_manager'],
            'title' => 'نمایشگاه علمی مدرسه', 'body' => 'این اعلان کاملاً ساختگی است و برای آزمودن انتشار و مشاهدهٔ اعلان‌هاست.',
            'audience' => json_encode(['all'], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
            'channels' => json_encode(['in_app'], JSON_THROW_ON_ERROR), 'status' => 'published', 'published_at' => $now,
        ]);

        $conversation = $this->id();
        $this->insert('conversations', [
            'id' => $conversation, 'organization_id' => $orgId, 'type' => 'direct',
            'title' => 'گفت‌وگوی نمونهٔ خانواده و مدرسه', 'student_id' => $students[0],
            'created_by' => $accounts['guardian'], 'is_locked' => false,
        ]);
        foreach ([[$accounts['guardian'], 'owner'], [$accounts['teacher'], 'member']] as [$userId, $memberRole]) {
            DB::table('conversation_members')->insert([
                'conversation_id' => $conversation, 'user_id' => $userId, 'member_role' => $memberRole,
                'created_at' => $now, 'updated_at' => $now,
            ]);
        }
        $this->insert('messages', [
            'id' => $this->id(), 'conversation_id' => $conversation, 'sender_id' => $accounts['teacher'],
            'body' => 'سلام، کارنامهٔ تمرینی آرمان آمادهٔ مشاهده است.',
            'attachments' => json_encode([], JSON_THROW_ON_ERROR), 'status' => 'sent',
        ]);

        $invoice = $this->id();
        $this->insert('invoices', [
            'id' => $invoice, 'organization_id' => $orgId, 'student_id' => $students[0],
            'number' => 'DEMO-1405-0001', 'title' => 'هزینهٔ اردو (نمونه)', 'amount_rial' => 1500000,
            'paid_rial' => 0, 'due_date' => $now->copy()->addDays(14)->toDateString(), 'status' => 'unpaid',
            'metadata' => json_encode(['demo' => true], JSON_THROW_ON_ERROR),
        ]);
        $this->insert('payments', [
            'id' => $this->id(), 'organization_id' => $orgId, 'invoice_id' => $invoice,
            'payer_id' => $accounts['guardian'], 'provider' => 'demo', 'amount_rial' => 500000,
            'currency' => 'IRR', 'status' => 'initiated', 'idempotency_key' => 'demo-'.$invoice,
            'gateway_payload' => json_encode(['demo' => true, 'notice' => 'No real gateway call'], JSON_THROW_ON_ERROR),
        ]);

        $book = $this->id();
        $this->insert('library_books', [
            'id' => $book, 'organization_id' => $orgId, 'title' => 'قصه‌های علمی برای نوجوانان',
            'author' => 'نویسندهٔ نمونه', 'publisher' => 'انتشارات دمو', 'isbn' => 'DEMO-BOOK-001',
            'subject' => 'علوم', 'grade_level' => 'grade-7', 'language' => 'fa',
            'description' => 'رکورد کتاب ساختگی برای نمایش کتابخانه.', 'status' => 'active', 'created_by' => $accounts['school_manager'],
        ]);
        $copy = $this->id();
        $this->insert('library_copies', [
            'id' => $copy, 'organization_id' => $orgId, 'book_id' => $book, 'barcode' => 'DEMO-COPY-001', 'status' => 'loaned',
        ]);
        $this->insert('library_loans', [
            'id' => $this->id(), 'organization_id' => $orgId, 'book_copy_id' => $copy,
            'student_id' => $students[0], 'issued_by' => $accounts['school_manager'],
            'issued_on' => $now->copy()->subDays(2)->toDateString(), 'due_on' => $now->copy()->addDays(10)->toDateString(),
            'renewal_count' => 0, 'status' => 'open',
        ]);

        $menu = $this->id();
        $serviceAt = $now->copy()->addDays(2)->setTime(12, 0);
        $this->insert('nutrition_menus', [
            'id' => $menu, 'organization_id' => $orgId, 'title' => 'ناهار نمونه · خوراک سبزیجات',
            'description' => 'منوی ساختگی بدون اطلاعات سلامت یا محدودیت غذایی واقعی.',
            'service_at' => $serviceAt, 'order_closes_at' => $serviceAt->copy()->subHours(3),
            'capacity' => 30, 'status' => 'published', 'created_by' => $accounts['school_manager'],
        ]);
        $this->insert('nutrition_orders', [
            'id' => $this->id(), 'organization_id' => $orgId, 'menu_id' => $menu,
            'student_id' => $students[0], 'placed_by' => $accounts['guardian'], 'status' => 'reserved',
        ]);

        $vehicle = $this->id();
        $this->insert('transport_vehicles', [
            'id' => $vehicle, 'organization_id' => $orgId, 'label' => 'مینی‌بوس نمونه',
            'registration_number' => 'DEMO-TRANSIT', 'capacity' => 16, 'status' => 'active',
        ]);
        $route = $this->id();
        $this->insert('transport_routes', [
            'id' => $route, 'organization_id' => $orgId, 'route_name' => 'مسیر آبی',
            'direction' => 'inbound', 'vehicle_id' => $vehicle, 'driver_user_id' => $accounts['staff'], 'status' => 'active',
        ]);
        $stop = $this->id();
        $this->insert('transport_stops', [
            'id' => $stop, 'organization_id' => $orgId, 'route_id' => $route,
            'stop_name' => 'ایستگاه کتابخانه', 'sequence' => 1, 'planned_time' => '07:20:00', 'status' => 'active',
        ]);
        $this->insert('transport_assignments', [
            'id' => $this->id(), 'organization_id' => $orgId, 'route_id' => $route,
            'stop_id' => $stop, 'student_id' => $students[0], 'starts_on' => $now->toDateString(),
            'status' => 'active', 'created_by' => $accounts['school_manager'],
        ]);

        $this->insert('discipline_visibility_policies', [
            'id' => $this->id(), 'organization_id' => $orgId,
            'role_visibility' => json_encode(['teacher' => 'none', 'staff' => 'none', 'finance' => 'none', 'guardian' => 'full', 'student' => 'full'], JSON_THROW_ON_ERROR),
            'updated_by' => $accounts['school_manager'],
        ]);
        $this->insert('disciplinary_records', [
            'id' => $this->id(), 'organization_id' => $orgId, 'student_id' => $students[0],
            'classroom_id' => $classroom, 'incident_date' => $now->copy()->subDays(3)->toDateString(),
            'category' => 'رفتار مسئولانه', 'summary' => 'یادداشت تشویقی نمونه',
            'details' => 'این مورد صرفاً دادهٔ نمایشی و ساختگی است.', 'action_taken' => 'گفت‌وگوی سازنده',
            'status' => 'open', 'created_by' => $accounts['school_manager'], 'updated_by' => $accounts['school_manager'],
        ]);
        $this->insert('notes', [
            'id' => $this->id(), 'organization_id' => $orgId, 'student_id' => $students[0],
            'author_id' => $accounts['teacher'], 'title' => 'یادداشت آموزشی نمونه',
            'body' => 'در تمرین‌های گروهی مشارکت خوبی نشان داد.', 'visibility' => 'staff',
        ]);
        $this->insert('reminders', [
            'id' => $this->id(), 'organization_id' => $orgId, 'created_by' => $accounts['teacher'],
            'student_id' => $students[0], 'title' => 'مرور تمرین ریاضی',
            'body' => 'تمرین‌های فصل را مرور کنید.', 'remind_at' => $now->copy()->addDays(1),
            'recurrence' => 'none', 'status' => 'pending', 'channels' => json_encode(['in_app'], JSON_THROW_ON_ERROR),
        ]);
        $this->insert('notification_rules', [
            'id' => $this->id(), 'organization_id' => $orgId, 'event_key' => 'demo.sample', 'audience' => 'guardian',
            'channels' => json_encode(['in_app'], JSON_THROW_ON_ERROR), 'enabled' => true,
            'sms_fallback' => false, 'immediate' => true, 'defer_minutes' => 15,
            'title_template' => 'خوش آمدید، {school_name}',
            'body_template' => 'این پیام نمونه برای آشنایی با الگوی اعلان‌های مدرسه است.',
        ]);
        $this->insert('lms_notifications', [
            'id' => $this->id(), 'organization_id' => $orgId, 'recipient_id' => $accounts['guardian'],
            'event_key' => 'demo.sample', 'title' => 'به دموی مدرسه‌یار خوش آمدید',
            'body' => 'اطلاعات این حساب ساختگی است و می‌توانید امکانات را آزمایش کنید.',
            'data' => json_encode(['demo' => true], JSON_THROW_ON_ERROR),
        ]);

    }

    private function createUser(string $nationalId, string $name, bool $platformAdmin = false): string
    {
        $id = $this->id();
        $account = collect(config('demo.accounts', []))->firstWhere('id', $nationalId) ?? [];
        $emailRole = (string) ($account['role'] ?? 'demo_user');
        DB::table('users')->insert([
            'id' => $id,
            'name' => $name,
            'email' => $emailRole.'@demo.schoolyar.invalid',
            'national_id' => encrypt($nationalId),
            'national_id_hash' => app(IdentityHasher::class)->hash($nationalId),
            'password' => Hash::make((string) ($account['password'] ?? config('demo.password'))),
            'status' => 'active',
            'is_platform_admin' => $platformAdmin,
            'password_change_required' => false,
            'created_at' => now(), 'updated_at' => now(),
        ]);

        return $id;
    }

    /** @param array<string, mixed> $data */
    private function insert(string $table, array $data): array
    {
        $data += ['created_at' => now(), 'updated_at' => now()];
        DB::table($table)->insert($data);

        return $data;
    }

    private function id(): string
    {
        return (string) Str::ulid();
    }
}
