<?php

use App\Models\BotConnection;
use App\Models\Classroom;
use App\Models\Conversation;
use App\Models\Course;
use App\Models\CourseAssignment;
use App\Models\CourseLesson;
use App\Models\DisciplinaryRecord;
use App\Models\DisciplineVisibilityPolicy;
use App\Models\Exam;
use App\Models\ExamQuestion;
use App\Models\Family;
use App\Models\FamilyGuardian;
use App\Models\GradeReportPeriod;
use App\Models\GradeReportSnapshot;
use App\Models\GradeReportSnapshotReview;
use App\Models\Message;
use App\Models\MessageReport;
use App\Models\NutritionMenu;
use App\Models\Organization;
use App\Models\OrganizationIntegration;
use App\Models\OrganizationMembership;
use App\Models\Student;
use App\Models\StudentEnrollment;
use App\Models\User;
use App\Services\IdentityHasher;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

require __DIR__.'/../../vendor/autoload.php';

$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

$organization = Organization::create([
    'id' => (string) Str::ulid(),
    'name' => 'E2E Learning School',
    'slug' => 'e2e-school',
    'type' => 'school',
    'status' => 'active',
]);

$admin = User::create([
    'id' => (string) Str::ulid(),
    'name' => 'E2E School Manager',
    'national_id' => '9000000001',
    'national_id_hash' => app(IdentityHasher::class)->hash('9000000001'),
    'password' => Hash::make('Manager-E2E-Password-2026!'),
    'status' => 'active',
    'password_change_required' => false,
]);
$teacher = User::create([
    'id' => (string) Str::ulid(),
    'name' => 'E2E Teacher',
    'national_id' => '9000000002',
    'national_id_hash' => app(IdentityHasher::class)->hash('9000000002'),
    'password' => Hash::make('Teacher-E2E-Password-2026!'),
    'phone' => '09120000009', 'phone_verified_at' => now(),
    'status' => 'active',
    'password_change_required' => false,
]);
$moderator = User::create([
    'id' => (string) Str::ulid(), 'name' => 'E2E Moderator', 'national_id' => '9000000003',
    'national_id_hash' => app(IdentityHasher::class)->hash('9000000003'),
    'phone' => '09120000010', 'phone_verified_at' => now(),
    'password' => Hash::make('Moderator-E2E-Password-2026!'), 'status' => 'active', 'password_change_required' => false,
]);
$reporter = User::create([
    'id' => (string) Str::ulid(), 'name' => 'E2E Reporter', 'national_id' => '9000000004',
    'national_id_hash' => app(IdentityHasher::class)->hash('9000000004'),
    'password' => Hash::make('Reporter-E2E-Password-2026!'), 'status' => 'active', 'password_change_required' => false,
]);
$reportedUser = User::create([
    'id' => (string) Str::ulid(), 'name' => 'E2E Reported User', 'national_id' => '9000000005',
    'national_id_hash' => app(IdentityHasher::class)->hash('9000000005'),
    'password' => Hash::make('Reported-E2E-Password-2026!'), 'status' => 'active', 'password_change_required' => false,
]);
$multiRole = User::create([
    'id' => (string) Str::ulid(), 'name' => 'E2E Multi Role', 'national_id' => '9000000006',
    'national_id_hash' => app(IdentityHasher::class)->hash('9000000006'),
    'password' => Hash::make('MultiRole-E2E-Password-2026!'), 'status' => 'active', 'password_change_required' => false,
]);
$platformAdmin = User::create([
    'id' => (string) Str::ulid(), 'name' => 'E2E Platform Admin', 'national_id' => '9000000007',
    'national_id_hash' => app(IdentityHasher::class)->hash('9000000007'),
    'password' => Hash::make('Platform-E2E-Password-2026!'), 'status' => 'active', 'password_change_required' => false, 'is_platform_admin' => true,
]);

foreach ([[$admin, 'school_manager'], [$teacher, 'teacher'], [$moderator, 'staff'], [$reporter, 'teacher'], [$reportedUser, 'teacher']] as [$user,$role]) {
    OrganizationMembership::create([
        'id' => (string) Str::ulid(),
        'organization_id' => $organization->id,
        'user_id' => $user->id,
        'role_key' => $role,
        'permissions' => [],
        'status' => 'active',
    ]);
}
foreach (['teacher', 'finance'] as $multiRoleKey) {
    OrganizationMembership::create([
        'id' => (string) Str::ulid(), 'organization_id' => $organization->id, 'user_id' => $multiRole->id,
        'role_key' => $multiRoleKey, 'permissions' => [], 'status' => 'active',
    ]);
}

$reportedConversation = Conversation::create([
    'id' => (string) Str::ulid(), 'organization_id' => $organization->id, 'type' => 'direct',
    'title' => 'E2E Moderation Queue', 'created_by' => $reportedUser->id, 'is_locked' => false,
]);
$reportedConversation->members()->attach($reportedUser->id, ['member_role' => 'owner']);
$reportedConversation->members()->attach($reporter->id, ['member_role' => 'member']);
$reportedMessage = Message::create([
    'id' => (string) Str::ulid(), 'conversation_id' => $reportedConversation->id, 'sender_id' => $reportedUser->id,
    'body' => 'E2E confidential reported message', 'attachments' => [], 'status' => 'sent',
]);
MessageReport::create([
    'id' => (string) Str::ulid(), 'organization_id' => $organization->id, 'conversation_id' => $reportedConversation->id,
    'message_id' => $reportedMessage->id, 'reporter_id' => $reporter->id, 'reason' => 'E2E moderation report reason', 'status' => 'open',
]);

$course = Course::create([
    'id' => (string) Str::ulid(),
    'organization_id' => $organization->id,
    'created_by' => $teacher->id,
    'title' => 'E2E Grade Seven Course',
    'description' => 'Course seeded for browser journeys.',
    'subject' => 'Mathematics',
    'audience' => ['grade-7'],
    'status' => 'published',
    'published_at' => now(),
]);
CourseLesson::create([
    'id' => (string) Str::ulid(),
    'course_id' => $course->id,
    'title' => 'E2E First Lesson',
    'content_type' => 'text',
    'body' => 'Lesson content for browser tests.',
    'position' => 1,
    'is_published' => true,
]);
$assignment = CourseAssignment::create([
    'id' => (string) Str::ulid(),
    'course_id' => $course->id,
    'created_by' => $teacher->id,
    'title' => 'E2E Written Assignment',
    'instructions' => 'Submit a short answer.',
    'points' => 10,
    'due_at' => now()->addDays(10),
    'allow_late' => false,
    'status' => 'published',
    'published_at' => now(),
]);

$exam = Exam::create([
    'id' => (string) Str::ulid(),
    'organization_id' => $organization->id,
    'created_by' => $teacher->id,
    'title' => 'E2E Grade Seven Exam',
    'instructions' => 'Select the correct answer.',
    'audience' => ['grade-7'],
    'duration_seconds' => 1800,
    'attempt_limit' => 1,
    'allow_skip_unanswered' => true,
    'allow_answer_change' => true,
    'allow_review' => false,
    'published' => true,
    'status' => 'published',
    'opens_at' => now()->subHour(),
    'closes_at' => now()->addDays(10),
]);
ExamQuestion::create([
    'id' => (string) Str::ulid(),
    'exam_id' => $exam->id,
    'type' => 'single_choice',
    'prompt' => 'What is two plus two?',
    'options' => [['key' => 'A', 'text' => '4'], ['key' => 'B', 'text' => '5']],
    'answer_key' => json_encode('A'),
    'points' => 5,
    'position' => 1,
]);

OrganizationIntegration::create([
    'id' => (string) Str::ulid(),
    'organization_id' => $organization->id,
    'provider' => 'bot_telegram',
    'credentials' => ['webhook_secret' => 'e2e-local-webhook-secret'],
    'enabled' => true,
]);
OrganizationIntegration::create([
    'id' => (string) Str::ulid(),
    'organization_id' => $organization->id,
    'provider' => 'payment_zibal',
    'credentials' => ['merchant' => 'e2e-test-merchant'],
    'enabled' => true,
]);

$reportGuardian = User::create([
    'id' => (string) Str::ulid(), 'name' => 'E2E Report Guardian', 'national_id' => '7000000001',
    'national_id_hash' => app(IdentityHasher::class)->hash('7000000001'),
    'password' => Hash::make('Report-Guardian-Password-2026!'), 'status' => 'active', 'password_change_required' => false,
]);
$reportStudentAccount = User::create([
    'id' => (string) Str::ulid(), 'name' => 'E2E Report Student', 'national_id' => '7000000002',
    'national_id_hash' => app(IdentityHasher::class)->hash('7000000002'),
    'password' => Hash::make('Report-Student-Password-2026!'), 'status' => 'active', 'password_change_required' => false,
]);
$reportReviewer = User::create([
    'id' => (string) Str::ulid(), 'name' => 'E2E Independent Report Reviewer', 'national_id' => '7000000003',
    'national_id_hash' => app(IdentityHasher::class)->hash('7000000003'),
    'password' => Hash::make('Report-Reviewer-Password-2026!'), 'status' => 'active', 'password_change_required' => false,
]);
foreach ([[$reportGuardian, 'guardian'], [$reportStudentAccount, 'student'], [$reportReviewer, 'school_manager']] as [$reportUser,$role]) {
    OrganizationMembership::create([
        'id' => (string) Str::ulid(), 'organization_id' => $organization->id, 'user_id' => $reportUser->id,
        'role_key' => $role, 'permissions' => [], 'status' => 'active',
    ]);
}
$reportFamily = Family::create([
    'id' => (string) Str::ulid(), 'organization_id' => $organization->id, 'created_by' => $admin->id,
    'title' => 'E2E Report Family', 'registration_status' => 'approved',
]);
$otherFamily = Family::create([
    'id' => (string) Str::ulid(), 'organization_id' => $organization->id, 'created_by' => $admin->id,
    'title' => 'E2E Other Report Family', 'registration_status' => 'approved',
]);
FamilyGuardian::create([
    'id' => (string) Str::ulid(), 'family_id' => $reportFamily->id, 'user_id' => $reportGuardian->id,
    'name' => 'E2E Report Guardian', 'relationship' => 'parent', 'is_primary' => true, 'is_deceased' => false, 'verification_status' => 'otp_verified',
]);
BotConnection::create([
    'id' => (string) Str::ulid(), 'organization_id' => $organization->id, 'user_id' => $reportGuardian->id,
    'platform' => 'telegram', 'external_chat_id' => 'e2e-report-guardian-chat', 'status' => 'active', 'connected_at' => now(),
]);
$reportClass = Classroom::create([
    'id' => (string) Str::ulid(), 'organization_id' => $organization->id, 'academic_year' => '1405-1406',
    'grade' => 'grade-7', 'field_of_study' => '', 'section_name' => 'E2E-Reports', 'status' => 'active',
]);
$reportStudents = [];
foreach ([
    [$reportFamily, $reportStudentAccount, 'E2E-REPORT-OWN', 'E2E Report', 'Student', '7000000011'],
    [$otherFamily, null, 'E2E-REPORT-OTHER', 'Private Other', 'Student', '7000000012'],
] as [$family,$account,$number,$firstName,$lastName,$nationalId]) {
    $reportStudent = Student::create([
        'id' => (string) Str::ulid(), 'organization_id' => $organization->id, 'family_id' => $family->id,
        'user_id' => $account?->id, 'student_number' => $number, 'national_id' => $nationalId,
        'national_id_hash' => app(IdentityHasher::class)->hash($nationalId), 'first_name' => $firstName,
        'last_name' => $lastName, 'grade' => 'grade-7', 'registration_status' => 'active', 'approved_at' => now(), 'approved_by' => $admin->id,
    ]);
    StudentEnrollment::create([
        'id' => (string) Str::ulid(), 'organization_id' => $organization->id, 'student_id' => $reportStudent->id,
        'classroom_id' => $reportClass->id, 'academic_year' => '1405-1406', 'grade' => 'grade-7', 'class_name' => 'E2E-Reports',
        'status' => 'active', 'starts_on' => now()->toDateString(),
    ]);
    $reportStudents[] = $reportStudent;
}
DisciplineVisibilityPolicy::create([
    'id' => (string) Str::ulid(), 'organization_id' => $organization->id,
    'role_visibility' => ['teacher' => 'none', 'staff' => 'none', 'finance' => 'none', 'guardian' => 'full', 'student' => 'full'],
    'updated_by' => $admin->id,
]);
DisciplinaryRecord::create([
    'id' => (string) Str::ulid(), 'organization_id' => $organization->id, 'student_id' => $reportStudents[0]->id,
    'classroom_id' => $reportClass->id, 'incident_date' => now()->subDays(2)->toDateString(),
    'category' => 'پیگیری آموزشی', 'summary' => 'E2E Disciplinary Appeal Record',
    'details' => 'Seeded discipline record for appeal browser journey.', 'action_taken' => null,
    'status' => 'open', 'created_by' => $admin->id, 'updated_by' => $admin->id,
]);
$nutritionService = now()->addDays(2)->setTime(12, 0);
NutritionMenu::create([
    'id' => (string) Str::ulid(), 'organization_id' => $organization->id, 'title' => 'E2E Nutrition Lunch',
    'description' => 'Menu fixture without payment or health data.', 'service_at' => $nutritionService,
    'order_closes_at' => $nutritionService->copy()->subHours(3), 'capacity' => 1,
    'status' => 'published', 'created_by' => $admin->id,
]);
$reportPeriod = GradeReportPeriod::create([
    'id' => (string) Str::ulid(), 'organization_id' => $organization->id, 'academic_year' => '1405-1406',
    'name' => 'نیم‌سال E2E', 'period_type' => 'semester', 'starts_on' => now()->subMonth()->toDateString(),
    'ends_on' => now()->addMonth()->toDateString(), 'status' => 'active', 'created_by' => $admin->id,
]);
$reportRows = [];
foreach ($reportStudents as $index => $reportStudent) {
    $reportRows[] = [
        'student_id' => $reportStudent->id, 'student_name' => trim($reportStudent->first_name.' '.$reportStudent->last_name),
        'student_number' => $reportStudent->student_number, 'components' => ['final' => ['label' => 'نهایی', 'weight' => 1, 'score' => 18 - $index]],
        'calculated_score' => 18 - $index, 'pass_status' => true, 'missing_components' => [],
    ];
}
$e2eSnapshot = GradeReportSnapshot::create([
    'id' => (string) Str::ulid(), 'organization_id' => $organization->id, 'classroom_id' => $reportClass->id,
    'report_period_id' => $reportPeriod->id, 'subject_code' => 'MATH', 'version' => 1,
    'source_assessment_revisions' => ['e2e' => '1'],
    'report_payload' => [
        'status' => 'published', 'period' => $reportPeriod->name, 'subject_code' => 'MATH', 'assessment_count' => 1,
        'profile' => ['name' => 'E2E Approved Profile', 'version' => 1], 'rows' => $reportRows,
    ],
    'status' => 'published', 'published_by' => $admin->id, 'published_at' => now(),
]);
GradeReportSnapshotReview::create([
    'id' => (string) Str::ulid(), 'organization_id' => $organization->id, 'snapshot_id' => $e2eSnapshot->id,
    'reviewer_id' => $reportReviewer->id, 'decision' => 'approved', 'reason' => 'E2E independent approval',
    'reviewed_at' => now(),
]);
GradeReportSnapshot::create([
    'id' => (string) Str::ulid(), 'organization_id' => $organization->id, 'classroom_id' => $reportClass->id,
    'report_period_id' => $reportPeriod->id, 'subject_code' => 'SCI', 'version' => 1,
    'source_assessment_revisions' => ['e2e_pending' => '1'],
    'report_payload' => [
        'status' => 'pending_review', 'period' => $reportPeriod->name, 'subject_code' => 'SCI', 'assessment_count' => 1,
        'profile' => ['name' => 'E2E Pending Approval Profile', 'version' => 1], 'rows' => $reportRows,
    ],
    'status' => 'published', 'published_by' => $admin->id, 'published_at' => now()->addSecond(),
]);

fwrite(STDOUT, "E2E fixtures seeded for organization {$organization->id}; course {$course->id}; assignment {$assignment->id}; exam {$exam->id}; grade report with privacy boundary.\n");
