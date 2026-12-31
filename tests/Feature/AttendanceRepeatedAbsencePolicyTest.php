<?php

namespace Tests\Feature;

use App\Models\AttendanceRecord;
use App\Models\AttendanceRepeatedAbsencePolicy;
use App\Models\AttendanceSession;
use App\Models\Classroom;
use App\Models\Family;
use App\Models\FamilyGuardian;
use App\Models\LmsNotification;
use App\Models\Organization;
use App\Models\OrganizationMembership;
use App\Models\Student;
use App\Models\StudentEnrollment;
use App\Models\User;
use App\Services\RepeatedAbsencePolicyService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Tests\TestCase;

class AttendanceRepeatedAbsencePolicyTest extends TestCase
{
    use RefreshDatabase;

    private function user(string $name): User
    {
        return User::create(['id' => (string) Str::ulid(), 'name' => $name, 'password' => 'long-test-password', 'status' => 'active', 'password_change_required' => false]);
    }

    private function organization(string $name): Organization
    {
        return Organization::create(['id' => (string) Str::ulid(), 'name' => $name, 'slug' => Str::slug($name).'-'.Str::lower(Str::random(8)), 'type' => 'school', 'status' => 'active']);
    }

    private function membership(Organization $organization, User $user, string $role, array $permissions = []): void
    {
        OrganizationMembership::create(['id' => (string) Str::ulid(), 'organization_id' => $organization->id, 'user_id' => $user->id, 'role_key' => $role, 'permissions' => $permissions, 'status' => 'active']);
    }

    private function classroom(Organization $organization, string $name): Classroom
    {
        return Classroom::create(['id' => (string) Str::ulid(), 'organization_id' => $organization->id, 'academic_year' => '1405-1406', 'grade' => 'grade-7', 'field_of_study' => '', 'section_name' => $name, 'status' => 'active']);
    }

    private function student(Organization $organization, Classroom $classroom, string $number): Student
    {
        $student = Student::create(['id' => (string) Str::ulid(), 'organization_id' => $organization->id, 'student_number' => $number, 'first_name' => 'Student', 'last_name' => $number, 'grade' => 'grade-7', 'registration_status' => 'active']);
        StudentEnrollment::create(['id' => (string) Str::ulid(), 'organization_id' => $organization->id, 'student_id' => $student->id, 'classroom_id' => $classroom->id, 'academic_year' => '1405-1406', 'grade' => 'grade-7', 'class_name' => $classroom->section_name, 'status' => 'active', 'starts_on' => '2026-09-01']);

        return $student;
    }

    private function record(Organization $organization, Classroom $classroom, User $manager, Student $student, string $date, int $period, string $status, string $sessionStatus = 'submitted'): void
    {
        $session = AttendanceSession::where('organization_id', $organization->id)->where('classroom_id', $classroom->id)
            ->where('academic_year', $classroom->academic_year)->whereDate('attendance_date', $date)->where('period_number', $period)->first();
        if (! $session) {
            $session = AttendanceSession::create([
                'id' => (string) Str::ulid(), 'organization_id' => $organization->id, 'classroom_id' => $classroom->id,
                'academic_year' => $classroom->academic_year, 'attendance_date' => $date, 'period_number' => $period,
                'created_by' => $manager->id, 'submitted_by' => $sessionStatus === 'submitted' ? $manager->id : null,
                'submitted_at' => $sessionStatus === 'submitted' ? now() : null, 'status' => $sessionStatus,
            ]);
        }
        AttendanceRecord::create([
            'id' => (string) Str::ulid(), 'organization_id' => $organization->id, 'attendance_session_id' => $session->id,
            'student_id' => $student->id, 'status' => $status, 'marked_by' => $manager->id,
        ]);
    }

    public function test_school_policy_can_be_saved_and_alerts_respect_measurement_unit_and_excused_setting(): void
    {
        $this->travelTo(Carbon::parse('2026-12-18 12:00:00'));
        $organization = $this->organization('Repeated absence school');
        $manager = $this->user('School manager');
        $this->membership($organization, $manager, 'school_manager');
        $classroom = $this->classroom($organization, '7A');
        $sameDayStudent = $this->student($organization, $classroom, 'RA-1');
        $twoDayStudent = $this->student($organization, $classroom, 'RA-2');
        $headers = ['X-Organization-ID' => $organization->id, 'X-Organization-Role' => 'school_manager'];

        $this->actingAs($manager)->withHeaders($headers)->getJson('/api/admin/attendance/repeated-absence-policy')->assertOk()->assertJsonPath('policy.enabled', false)->assertJsonPath('policy.configured', false);
        $this->actingAs($manager)->withHeaders($headers)->getJson('/api/attendance/repeated-absence-alerts')->assertOk()->assertJsonPath('policy_enabled', false)->assertJsonCount(0, 'data');
        $policy = ['enabled' => true, 'lookback_days' => 30, 'threshold' => 2, 'threshold_mode' => 'count', 'percentage_threshold' => null, 'escalation_rules' => [], 'measurement_unit' => 'days', 'scope_mode' => 'classroom', 'count_excused' => false, 'count_late' => true, 'late_weight' => 0.5, 'follow_up_action' => 'report_only', 'cooldown_days' => 7];
        $this->actingAs($manager)->withHeaders($headers)->putJson('/api/admin/attendance/repeated-absence-policy', $policy)->assertOk()->assertJsonPath('policy.threshold', 2)->assertJsonPath('policy.measurement_unit', 'days')->assertJsonPath('policy.configured', true);

        $this->record($organization, $classroom, $manager, $sameDayStudent, '2026-12-17', 1, 'absent');
        $this->record($organization, $classroom, $manager, $sameDayStudent, '2026-12-17', 2, 'absent');
        $this->record($organization, $classroom, $manager, $twoDayStudent, '2026-12-16', 1, 'absent');
        $this->record($organization, $classroom, $manager, $twoDayStudent, '2026-12-17', 1, 'absent');
        $this->record($organization, $classroom, $manager, $twoDayStudent, '2026-12-18', 1, 'excused');
        $this->record($organization, $classroom, $manager, $sameDayStudent, '2026-12-18', 2, 'absent', 'draft');

        $alerts = $this->actingAs($manager)->withHeaders($headers)->getJson('/api/attendance/repeated-absence-alerts')->assertOk()->assertJsonPath('period.from', '2026-11-19')->assertJsonCount(1, 'data');
        $this->assertSame($twoDayStudent->id, $alerts->json('data.0.student_id'));
        $this->assertSame(2, $alerts->json('data.0.absent_count'));

        $policy['measurement_unit'] = 'sessions';
        $this->actingAs($manager)->withHeaders($headers)->putJson('/api/admin/attendance/repeated-absence-policy', $policy)->assertOk();
        $alerts = $this->actingAs($manager)->withHeaders($headers)->getJson('/api/attendance/repeated-absence-alerts')->assertOk()->assertJsonCount(2, 'data');
        $sameDayAlert = collect($alerts->json('data'))->firstWhere('student_id', $sameDayStudent->id);
        $this->assertSame(2, $sameDayAlert['absent_count']);

        $this->assertDatabaseHas('audit_events', ['organization_id' => $organization->id, 'event_key' => 'attendance.repeated_absence_policy.updated']);
    }

    public function test_policy_validation_permissions_and_tenant_scoped_class_filter_are_enforced(): void
    {
        $organization = $this->organization('Policy tenant');
        $otherOrganization = $this->organization('Other policy tenant');
        $manager = $this->user('Policy manager');
        $teacher = $this->user('Ordinary teacher');
        $this->membership($organization, $manager, 'school_manager');
        $this->membership($organization, $teacher, 'teacher');
        $classroom = $this->classroom($organization, '7A');
        $otherClassroom = $this->classroom($otherOrganization, 'Foreign');
        $managerHeaders = ['X-Organization-ID' => $organization->id, 'X-Organization-Role' => 'school_manager'];
        $teacherHeaders = ['X-Organization-ID' => $organization->id, 'X-Organization-Role' => 'teacher'];
        $payload = ['enabled' => true, 'lookback_days' => 400, 'threshold' => 0, 'measurement_unit' => 'hours', 'count_excused' => false, 'count_late' => true, 'late_weight' => 1.5];
        $this->actingAs($manager)->withHeaders($managerHeaders)->putJson('/api/admin/attendance/repeated-absence-policy', $payload)->assertUnprocessable()->assertJsonValidationErrors(['lookback_days', 'threshold', 'measurement_unit', 'late_weight']);
        $payload = ['enabled' => true, 'lookback_days' => 30, 'threshold' => 2, 'threshold_mode' => 'count', 'percentage_threshold' => null, 'escalation_rules' => [], 'measurement_unit' => 'days', 'scope_mode' => 'classroom', 'count_excused' => false, 'count_late' => true, 'late_weight' => 0.5, 'follow_up_action' => 'report_only', 'cooldown_days' => 7];
        $this->actingAs($teacher)->withHeaders($teacherHeaders)->putJson('/api/admin/attendance/repeated-absence-policy', $payload)->assertForbidden();
        $this->actingAs($teacher)->withHeaders($teacherHeaders)->getJson('/api/attendance/repeated-absence-alerts')->assertForbidden();

        $this->actingAs($manager)->withHeaders($managerHeaders)->putJson('/api/admin/attendance/repeated-absence-policy', $payload)->assertOk();
        $filtered = $this->actingAs($manager)->withHeaders($managerHeaders)->getJson('/api/attendance/repeated-absence-alerts?classroom_id='.$otherClassroom->id)->assertOk();
        $this->assertSame([], $filtered->json('data'));
        $this->assertDatabaseMissing('attendance_repeated_absence_policies', ['organization_id' => $otherOrganization->id]);
    }

    public function test_view_permission_can_read_alerts_but_not_change_policy(): void
    {
        $organization = $this->organization('Policy view school');
        $viewer = $this->user('Attendance viewer');
        $this->membership($organization, $viewer, 'staff', ['attendance.view' => true]);
        $headers = ['X-Organization-ID' => $organization->id, 'X-Organization-Role' => 'staff'];
        $this->actingAs($viewer)->withHeaders($headers)->getJson('/api/attendance/repeated-absence-alerts')->assertOk();
        $this->actingAs($viewer)->withHeaders($headers)->getJson('/api/admin/attendance/repeated-absence-policy')->assertForbidden();
    }

    public function test_follow_up_notifications_are_recipient_scoped_and_respect_cooldown(): void
    {
        $this->travelTo(Carbon::parse('2026-12-18 12:00:00'));
        $organization = $this->organization('Policy notifications');
        $manager = $this->user('Policy notification manager');
        $guardian = $this->user('Policy notification guardian');
        $this->membership($organization, $manager, 'school_manager');
        $this->membership($organization, $guardian, 'guardian');
        $family = Family::create(['id' => (string) Str::ulid(), 'organization_id' => $organization->id, 'created_by' => $manager->id, 'title' => 'Policy family', 'registration_status' => 'approved']);
        FamilyGuardian::create(['id' => (string) Str::ulid(), 'family_id' => $family->id, 'user_id' => $guardian->id, 'name' => 'Guardian', 'relationship' => 'parent', 'is_primary' => true, 'is_deceased' => false, 'verification_status' => 'otp_verified']);
        $classroom = $this->classroom($organization, '7A');
        $student = $this->student($organization, $classroom, 'RA-NOTIFY');
        $student->update(['family_id' => $family->id]);
        AttendanceRepeatedAbsencePolicy::create([
            'id' => (string) Str::ulid(), 'organization_id' => $organization->id, 'enabled' => true,
            'lookback_days' => 30, 'threshold' => 1, 'measurement_unit' => 'days', 'count_excused' => false,
            'count_late' => true, 'late_weight' => 0.5, 'follow_up_action' => 'notify_both', 'cooldown_days' => 7,
            'updated_by' => $manager->id,
        ]);
        $this->record($organization, $classroom, $manager, $student, '2026-12-18', 1, 'absent');
        $session = AttendanceSession::where('organization_id', $organization->id)->whereDate('attendance_date', '2026-12-18')->firstOrFail()->load('records');
        $service = app(RepeatedAbsencePolicyService::class);

        $service->processSubmittedSession($session);
        $this->assertSame(2, LmsNotification::where('organization_id', $organization->id)->where('event_key', 'attendance.repeated_absence')->count());
        $service->processSubmittedSession($session);
        $this->assertSame(2, LmsNotification::where('organization_id', $organization->id)->where('event_key', 'attendance.repeated_absence')->count());
        $recipients = LmsNotification::where('organization_id', $organization->id)->where('event_key', 'attendance.repeated_absence')->pluck('recipient_id')->sort()->values()->all();
        $expectedRecipients = [$manager->id, $guardian->id];
        sort($expectedRecipients);
        $this->assertSame($expectedRecipients, $recipients);
        $this->assertDatabaseHas('audit_events', ['organization_id' => $organization->id, 'event_key' => 'attendance.repeated_absence.action_taken']);

        $this->travel(8)->days();
        $service->processSubmittedSession($session);
        $this->assertSame(4, LmsNotification::where('organization_id', $organization->id)->where('event_key', 'attendance.repeated_absence')->count());
    }
}
