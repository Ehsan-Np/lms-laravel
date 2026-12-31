<?php

namespace Tests\Feature;

use App\Models\AttendanceRecord;
use App\Models\AttendanceSession;
use App\Models\Classroom;
use App\Models\Organization;
use App\Models\OrganizationMembership;
use App\Models\Student;
use App\Models\StudentEnrollment;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

class AttendanceApiTest extends TestCase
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

    private function classroom(Organization $organization, string $name = 'Class A'): Classroom
    {
        return Classroom::create(['id' => (string) Str::ulid(), 'organization_id' => $organization->id, 'academic_year' => '1405-1406', 'grade' => 'grade-7', 'field_of_study' => '', 'section_name' => $name, 'status' => 'active']);
    }

    private function student(Organization $organization, Classroom $classroom, string $number, string $startsOn = '2026-09-01'): Student
    {
        $student = Student::create(['id' => (string) Str::ulid(), 'organization_id' => $organization->id, 'student_number' => $number, 'first_name' => 'Student', 'last_name' => $number, 'grade' => 'grade-7', 'registration_status' => 'active']);
        StudentEnrollment::create(['id' => (string) Str::ulid(), 'organization_id' => $organization->id, 'student_id' => $student->id, 'classroom_id' => $classroom->id, 'academic_year' => '1405-1406', 'grade' => 'grade-7', 'class_name' => $classroom->section_name, 'status' => 'active', 'starts_on' => $startsOn]);

        return $student;
    }

    public function test_assigned_teacher_can_view_and_submit_exact_active_class_roster(): void
    {
        $organization = $this->organization('Attendance school');
        $teacher = $this->user('Assigned teacher');
        $this->membership($organization, $teacher, 'teacher');
        $classroom = $this->classroom($organization);
        $classroom->teachers()->attach($teacher->id);
        $first = $this->student($organization, $classroom, 'ATT-1');
        $second = $this->student($organization, $classroom, 'ATT-2');
        $headers = ['X-Organization-ID' => $organization->id, 'X-Organization-Role' => 'teacher'];

        $this->actingAs($teacher)->withHeaders($headers)->getJson('/api/attendance/roll?classroom_id='.$classroom->id.'&attendance_date=2026-10-10')->assertOk()->assertJsonCount(2, 'students');
        $payload = ['classroom_id' => $classroom->id, 'attendance_date' => '2026-10-10', 'status' => 'submitted', 'records' => [
            ['student_id' => $first->id, 'status' => 'present'], ['student_id' => $second->id, 'status' => 'absent'],
        ]];
        $response = $this->actingAs($teacher)->withHeaders($headers)->putJson('/api/attendance/roll', $payload)->assertCreated()->assertJsonPath('session.status', 'submitted');
        $this->assertDatabaseCount('attendance_sessions', 1);
        $this->assertDatabaseCount('attendance_records', 2);
        $this->assertDatabaseHas('attendance_records', ['organization_id' => $organization->id, 'attendance_session_id' => $response->json('session.id'), 'student_id' => $second->id, 'status' => 'absent']);
        $report = $this->actingAs($teacher)->withHeaders($headers)->getJson('/api/attendance/report?from=2026-10-01&to=2026-10-31&classroom_id='.$classroom->id)->assertOk()->assertJsonCount(2, 'data');
        $this->assertSame($second->id, $report->json('data.0.student_id'));
        $this->assertSame(1, $report->json('data.0.absent_count'));
        $this->assertSame(1, $report->json('data.0.absent_days'));
        $this->assertSame(1, $report->json('data.1.present_count'));

        $print = $this->actingAs($teacher)->withHeaders($headers)
            ->getJson('/api/attendance/report/print-data?from=2026-10-01&to=2026-10-31&classroom_id='.$classroom->id)
            ->assertOk()->assertJsonPath('title', 'گزارش تجمیعی حضور و غیاب')->assertJsonCount(11, 'columns')->assertJsonCount(2, 'rows');
        $this->assertSame('ATT-2', $print->json('rows.0.student_number'));

        $this->actingAs($teacher)->withHeaders($headers)
            ->get('/api/attendance/report/export-xlsx?from=2026-10-01&to=2026-10-31&classroom_id='.$classroom->id)
            ->assertOk()->assertHeader('content-type', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
        $this->assertDatabaseHas('audit_events', ['organization_id' => $organization->id, 'event_key' => 'attendance.report.exported_xlsx']);
    }

    public function test_submission_requires_complete_roster_and_submitted_record_requires_manager_correction_reason(): void
    {
        $organization = $this->organization('Attendance correction school');
        $manager = $this->user('Attendance manager');
        $teacher = $this->user('Attendance teacher');
        $this->membership($organization, $manager, 'school_manager');
        $this->membership($organization, $teacher, 'teacher');
        $classroom = $this->classroom($organization);
        $classroom->teachers()->attach($teacher->id);
        $first = $this->student($organization, $classroom, 'ATT-C1');
        $second = $this->student($organization, $classroom, 'ATT-C2');
        $headers = ['X-Organization-ID' => $organization->id, 'X-Organization-Role' => 'teacher'];
        $incomplete = ['classroom_id' => $classroom->id, 'attendance_date' => '2026-10-10', 'status' => 'submitted', 'records' => [['student_id' => $first->id, 'status' => 'present']]];
        $this->actingAs($teacher)->withHeaders($headers)->putJson('/api/attendance/roll', $incomplete)->assertUnprocessable();

        $complete = ['classroom_id' => $classroom->id, 'attendance_date' => '2026-10-10', 'status' => 'submitted', 'records' => [['student_id' => $first->id, 'status' => 'present'], ['student_id' => $second->id, 'status' => 'late']]];
        $this->actingAs($teacher)->withHeaders($headers)->putJson('/api/attendance/roll', $complete)->assertCreated();
        $teacherRevision = array_merge($complete, ['records' => [['student_id' => $first->id, 'status' => 'absent'], ['student_id' => $second->id, 'status' => 'late']]]);
        $this->actingAs($teacher)->withHeaders($headers)->putJson('/api/attendance/roll', $teacherRevision)->assertForbidden();

        $managerHeaders = ['X-Organization-ID' => $organization->id, 'X-Organization-Role' => 'school_manager'];
        $teacherRevision['correction_reason'] = 'اصلاح پس از بازبینی دفتر کلاس';
        $this->actingAs($manager)->withHeaders($managerHeaders)->putJson('/api/attendance/roll', $teacherRevision)->assertOk();
        $this->assertDatabaseHas('attendance_records', ['student_id' => $first->id, 'status' => 'absent']);
        $this->assertDatabaseHas('attendance_sessions', ['organization_id' => $organization->id, 'correction_reason' => 'اصلاح پس از بازبینی دفتر کلاس']);
    }

    public function test_teacher_cannot_access_an_unassigned_class_or_student_from_another_organization(): void
    {
        $organization = $this->organization('Attendance boundary school');
        $otherOrganization = $this->organization('Other attendance school');
        $teacher = $this->user('Unassigned teacher');
        $this->membership($organization, $teacher, 'teacher');
        $classroom = $this->classroom($organization);
        $otherClassroom = $this->classroom($otherOrganization, 'Other class');
        $this->student($organization, $classroom, 'ATT-B1');
        $foreignStudent = $this->student($otherOrganization, $otherClassroom, 'ATT-X1');
        $headers = ['X-Organization-ID' => $organization->id, 'X-Organization-Role' => 'teacher'];

        $this->actingAs($teacher)->withHeaders($headers)->getJson('/api/attendance/roll?classroom_id='.$classroom->id.'&attendance_date=2026-10-10')->assertForbidden();
        $this->actingAs($teacher)->withHeaders($headers)->getJson('/api/attendance/report?from=2026-10-01&to=2026-10-31&classroom_id='.$classroom->id)->assertOk()->assertJsonCount(0, 'data');
        $this->actingAs($teacher)->withHeaders($headers)->putJson('/api/attendance/roll', ['classroom_id' => $classroom->id, 'attendance_date' => '2026-10-10', 'status' => 'draft', 'records' => [['student_id' => $foreignStudent->id, 'status' => 'present']]])->assertForbidden();
        $this->assertDatabaseCount('attendance_sessions', 0);
        $this->assertDatabaseCount('attendance_records', 0);
    }

    public function test_student_can_only_read_own_submitted_attendance(): void
    {
        $organization = $this->organization('Student attendance school');
        $teacher = $this->user('Roster manager');
        $studentUser = $this->user('Student account');
        $otherStudentUser = $this->user('Other student account');
        $this->membership($organization, $teacher, 'school_manager');
        $this->membership($organization, $studentUser, 'student');
        $this->membership($organization, $otherStudentUser, 'student');
        $classroom = $this->classroom($organization);
        $student = $this->student($organization, $classroom, 'ATT-ME');
        $student->update(['user_id' => $studentUser->id]);
        $otherStudent = $this->student($organization, $classroom, 'ATT-OTHER');
        $otherStudent->update(['user_id' => $otherStudentUser->id]);
        $session = AttendanceSession::create(['id' => (string) Str::ulid(), 'organization_id' => $organization->id, 'classroom_id' => $classroom->id, 'academic_year' => $classroom->academic_year, 'attendance_date' => '2026-10-10', 'period_number' => 0, 'created_by' => $teacher->id, 'submitted_by' => $teacher->id, 'submitted_at' => now(), 'status' => 'submitted']);
        foreach ([[$student, 'present'], [$otherStudent, 'absent']] as [$recordedStudent, $status]) {
            AttendanceRecord::create(['id' => (string) Str::ulid(), 'organization_id' => $organization->id, 'attendance_session_id' => $session->id, 'student_id' => $recordedStudent->id, 'status' => $status, 'marked_by' => $teacher->id]);
        }

        $headers = ['X-Organization-ID' => $organization->id, 'X-Organization-Role' => 'student'];
        $result = $this->actingAs($studentUser)->withHeaders($headers)->getJson('/api/attendance/mine')->assertOk()->assertJsonCount(1, 'data');
        $this->assertSame($student->id, $result->json('data.0.student.id'));
        $this->assertSame('present', $result->json('data.0.status'));
        $this->actingAs($studentUser)->withHeaders($headers)->getJson('/api/attendance/mine?student_id='.$otherStudent->id)->assertForbidden();
        $this->actingAs($studentUser)->withHeaders($headers)->getJson('/api/attendance/report?from=2026-10-01&to=2026-10-31')->assertForbidden();
    }
}
