<?php

namespace Tests\Feature;

use App\Models\Course;
use App\Models\CourseAssignment;
use App\Models\Exam;
use App\Models\Organization;
use App\Models\OrganizationMembership;
use App\Models\Student;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

class CalendarTest extends TestCase
{
    use RefreshDatabase;

    private function user(string $name): User
    {
        return User::create(['id' => (string) Str::ulid(), 'name' => $name, 'password' => 'long-test-password', 'status' => 'active', 'password_change_required' => false]);
    }

    private function membership(Organization $org, User $user, string $role): void
    {
        OrganizationMembership::create(['id' => (string) Str::ulid(), 'organization_id' => $org->id, 'user_id' => $user->id, 'role_key' => $role, 'permissions' => [], 'status' => 'active']);
    }

    private function org(): Organization
    {
        return Organization::create(['id' => (string) Str::ulid(), 'name' => 'Calendar school', 'slug' => 'cal-'.Str::lower(Str::random(8)), 'type' => 'school', 'status' => 'active']);
    }

    public function test_student_calendar_only_contains_events_for_accessible_courses_and_exams(): void
    {
        $org = $this->org();
        $teacher = $this->user('Teacher');
        $learner = $this->user('Learner');
        $this->membership($org, $teacher, 'teacher');
        $this->membership($org, $learner, 'student');
        $student = Student::create(['id' => (string) Str::ulid(), 'organization_id' => $org->id, 'user_id' => $learner->id, 'student_number' => 'CAL-1', 'first_name' => 'Learner', 'last_name' => 'One', 'grade' => 'grade-7', 'registration_status' => 'active']);
        $visible = Course::create(['id' => (string) Str::ulid(), 'organization_id' => $org->id, 'created_by' => $teacher->id, 'title' => 'Grade seven', 'audience' => ['grade-7'], 'status' => 'published']);
        $hidden = Course::create(['id' => (string) Str::ulid(), 'organization_id' => $org->id, 'created_by' => $teacher->id, 'title' => 'Grade eight', 'audience' => ['grade-8'], 'status' => 'published']);
        CourseAssignment::create(['id' => (string) Str::ulid(), 'course_id' => $visible->id, 'created_by' => $teacher->id, 'title' => 'Visible assignment', 'points' => 10, 'due_at' => now()->addDays(5), 'status' => 'published']);
        CourseAssignment::create(['id' => (string) Str::ulid(), 'course_id' => $hidden->id, 'created_by' => $teacher->id, 'title' => 'Hidden assignment', 'points' => 10, 'due_at' => now()->addDays(6), 'status' => 'published']);
        foreach ([['Visible exam', ['grade-7']], ['Hidden exam', ['grade-8']]] as [$title,$audience]) {
            Exam::create(['id' => (string) Str::ulid(), 'organization_id' => $org->id, 'created_by' => $teacher->id, 'title' => $title, 'audience' => $audience, 'opens_at' => now()->addDays(7), 'duration_seconds' => 1800, 'published' => true, 'status' => 'published']);
        }
        $events = $this->actingAs($learner)->withHeaders(['X-Organization-ID' => $org->id, 'X-Organization-Role' => 'student'])->getJson('/api/calendar?from='.now()->toDateString().'&to='.now()->addDays(30)->toDateString())->assertOk()->json('data');
        $titles = array_column($events, 'title');
        $this->assertContains('Visible assignment', $titles);
        $this->assertContains('Visible exam', $titles);
        $this->assertNotContains('Hidden assignment', $titles);
        $this->assertNotContains('Hidden exam', $titles);
        $this->assertNotEmpty($student->id);
    }

    public function test_calendar_uses_only_the_student_records_in_the_selected_role_context(): void
    {
        $org = $this->org();
        $owner = $this->user('Course owner');
        $dualRole = $this->user('Teacher and student');
        $this->membership($org, $owner, 'teacher');
        $this->membership($org, $dualRole, 'teacher');
        $this->membership($org, $dualRole, 'student');
        $student = Student::create(['id' => (string) Str::ulid(), 'organization_id' => $org->id, 'user_id' => $dualRole->id, 'student_number' => 'CAL-DUAL-1', 'first_name' => 'Dual', 'last_name' => 'Role', 'grade' => 'grade-7', 'registration_status' => 'active']);
        $course = Course::create(['id' => (string) Str::ulid(), 'organization_id' => $org->id, 'created_by' => $owner->id, 'title' => 'Student-only course', 'audience' => [$student->id], 'status' => 'published']);
        CourseAssignment::create(['id' => (string) Str::ulid(), 'course_id' => $course->id, 'created_by' => $owner->id, 'title' => 'Student-only assignment', 'points' => 10, 'due_at' => now()->addDays(5), 'status' => 'published']);
        $from = now()->toDateString();
        $to = now()->addDays(30)->toDateString();
        $teacherEvents = $this->actingAs($dualRole)->withHeaders(['X-Organization-ID' => $org->id, 'X-Organization-Role' => 'teacher'])->getJson('/api/calendar?from='.$from.'&to='.$to)->assertOk()->json('data');
        $this->assertNotContains('Student-only assignment', array_column($teacherEvents, 'title'));
        $studentEvents = $this->actingAs($dualRole)->withHeaders(['X-Organization-ID' => $org->id, 'X-Organization-Role' => 'student'])->getJson('/api/calendar?from='.$from.'&to='.$to)->assertOk()->json('data');
        $this->assertContains('Student-only assignment', array_column($studentEvents, 'title'));
    }

    public function test_course_edits_create_auditable_snapshots_visible_only_to_course_managers(): void
    {
        $org = $this->org();
        $teacher = $this->user('Owner');
        $this->membership($org, $teacher, 'teacher');
        $course = Course::create(['id' => (string) Str::ulid(), 'organization_id' => $org->id, 'created_by' => $teacher->id, 'title' => 'Draft title', 'audience' => [], 'status' => 'draft']);
        $headers = ['X-Organization-ID' => $org->id, 'X-Organization-Role' => 'teacher'];
        $this->actingAs($teacher)->withHeaders($headers)->patchJson('/api/courses/'.$course->id, ['title' => 'Revised title'])->assertOk();
        $this->actingAs($teacher)->withHeaders($headers)->patchJson('/api/courses/'.$course->id, ['title' => 'Latest title'])->assertOk();
        $other = $this->user('Unrelated teacher');
        $this->membership($org, $other, 'teacher');
        $this->actingAs($other)->withHeaders($headers)->getJson('/api/courses/'.$course->id.'/revisions')->assertForbidden();
        $response = $this->actingAs($teacher)->withHeaders($headers)->getJson('/api/courses/'.$course->id.'/revisions')->assertOk()->assertJsonPath('data.0.revision_number', 2)->assertJsonPath('data.1.revision_number', 1)->assertJsonPath('data.1.snapshot.course.title', 'Revised title');
        $this->assertSame('course.updated', $response->json('data.0.change_type'));
        $source = $response->json('data.1.id');
        $this->actingAs($teacher)->withHeaders($headers)->postJson('/api/courses/'.$course->id.'/revisions/'.$source.'/restore')->assertOk()->assertJsonPath('course.title', 'Revised title');
        $this->assertDatabaseHas('courses', ['id' => $course->id, 'title' => 'Revised title']);
        $this->actingAs($teacher)->withHeaders($headers)->getJson('/api/courses/'.$course->id.'/revisions')->assertOk()->assertJsonPath('data.0.revision_number', 3)->assertJsonPath('data.0.change_type', 'course.restored');
    }

    public function test_calendar_rejects_ranges_longer_than_ninety_days(): void
    {
        $org = $this->org();
        $user = $this->user('Manager');
        $this->membership($org, $user, 'school_manager');
        $this->actingAs($user)->withHeaders(['X-Organization-ID' => $org->id, 'X-Organization-Role' => 'school_manager'])->getJson('/api/calendar?from=2026-01-01&to=2026-04-10')->assertUnprocessable();
    }
}
