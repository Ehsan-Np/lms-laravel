<?php

namespace Tests\Feature;

use App\Models\BotConnection;
use App\Models\Course;
use App\Models\CourseAssignment;
use App\Models\CourseLesson;
use App\Models\Family;
use App\Models\FamilyGuardian;
use App\Models\Organization;
use App\Models\OrganizationMembership;
use App\Models\Student;
use App\Models\User;
use App\Services\StudentAccessScope;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Mockery;
use Tests\TestCase;

class StudentAccessRevocationRaceTest extends TestCase
{
    use RefreshDatabase;

    private function user(string $name): User
    {
        return User::create(['id' => (string) Str::ulid(), 'name' => $name, 'password' => 'long-test-password', 'status' => 'active', 'password_change_required' => false]);
    }

    private function organization(): Organization
    {
        return Organization::create(['id' => (string) Str::ulid(), 'name' => 'Revocation race school', 'slug' => 'revocation-race-'.Str::lower(Str::random(8)), 'type' => 'school', 'status' => 'active']);
    }

    public function test_lesson_progress_rechecks_student_membership_inside_the_write_transaction(): void
    {
        $org = $this->organization();
        $teacher = $this->user('Teacher');
        $learner = $this->user('Learner');
        OrganizationMembership::create(['id' => (string) Str::ulid(), 'organization_id' => $org->id, 'user_id' => $teacher->id, 'role_key' => 'teacher', 'permissions' => [], 'status' => 'active']);
        $membership = OrganizationMembership::create(['id' => (string) Str::ulid(), 'organization_id' => $org->id, 'user_id' => $learner->id, 'role_key' => 'student', 'permissions' => [], 'status' => 'active']);
        $student = Student::create(['id' => (string) Str::ulid(), 'organization_id' => $org->id, 'user_id' => $learner->id, 'student_number' => 'RACE-STUDENT-1', 'first_name' => 'Learner', 'last_name' => 'One', 'grade' => 'grade-7', 'registration_status' => 'active']);
        $course = Course::create(['id' => (string) Str::ulid(), 'organization_id' => $org->id, 'created_by' => $teacher->id, 'title' => 'Race course', 'audience' => ['grade-7'], 'status' => 'published']);
        $lesson = CourseLesson::create(['id' => (string) Str::ulid(), 'course_id' => $course->id, 'title' => 'Race lesson', 'content_type' => 'text', 'body' => 'Lesson', 'position' => 1, 'is_published' => true]);
        $real = app(StudentAccessScope::class);
        $scope = Mockery::mock(StudentAccessScope::class)->makePartial();
        $scope->shouldReceive('forActiveRole')->andReturnUsing(fn ($organizationId, $user, $activeMembership) => $real->forActiveRole($organizationId, $user, $activeMembership));
        $scope->shouldReceive('lockForActiveRole')->once()->andReturnUsing(function ($organizationId, $user, $activeMembership, $studentId) use ($real, $membership) {
            $membership->update(['status' => 'suspended']);

            return $real->lockForActiveRole($organizationId, $user, $activeMembership, $studentId);
        });
        $this->app->instance(StudentAccessScope::class, $scope);

        $this->actingAs($learner)->withHeaders(['X-Organization-ID' => $org->id, 'X-Organization-Role' => 'student'])->postJson('/api/courses/'.$course->id.'/lessons/'.$lesson->id.'/progress', ['completed' => true])->assertForbidden();
        $this->assertDatabaseMissing('lesson_progress', ['lesson_id' => $lesson->id, 'student_id' => $student->id]);
        $this->assertDatabaseHas('organization_memberships', ['id' => $membership->id, 'status' => 'active']);
    }

    public function test_assignment_submission_rechecks_guardian_link_inside_the_write_transaction(): void
    {
        $org = $this->organization();
        $guardian = $this->user('Guardian');
        $teacher = $this->user('Teacher');
        OrganizationMembership::create(['id' => (string) Str::ulid(), 'organization_id' => $org->id, 'user_id' => $guardian->id, 'role_key' => 'guardian', 'permissions' => [], 'status' => 'active']);
        OrganizationMembership::create(['id' => (string) Str::ulid(), 'organization_id' => $org->id, 'user_id' => $teacher->id, 'role_key' => 'teacher', 'permissions' => [], 'status' => 'active']);
        $family = Family::create(['id' => (string) Str::ulid(), 'organization_id' => $org->id, 'created_by' => $guardian->id, 'title' => 'Revoked family', 'registration_status' => 'approved']);
        $guardianLink = FamilyGuardian::create(['id' => (string) Str::ulid(), 'family_id' => $family->id, 'user_id' => $guardian->id, 'name' => 'Guardian', 'relationship' => 'parent', 'is_primary' => true, 'is_deceased' => false, 'verification_status' => 'otp_verified']);
        BotConnection::create(['id' => (string) Str::ulid(), 'organization_id' => $org->id, 'user_id' => $guardian->id, 'platform' => 'telegram', 'external_chat_id' => 'race-guardian-'.Str::random(8), 'status' => 'active', 'connected_at' => now()]);
        $student = Student::create(['id' => (string) Str::ulid(), 'organization_id' => $org->id, 'family_id' => $family->id, 'student_number' => 'RACE-CHILD-1', 'first_name' => 'Child', 'last_name' => 'One', 'grade' => 'grade-8', 'registration_status' => 'active']);
        $course = Course::create(['id' => (string) Str::ulid(), 'organization_id' => $org->id, 'created_by' => $teacher->id, 'title' => 'Guardian course', 'audience' => ['grade-8'], 'status' => 'published']);
        $assignment = CourseAssignment::create(['id' => (string) Str::ulid(), 'course_id' => $course->id, 'created_by' => $teacher->id, 'title' => 'Guardian task', 'points' => 10, 'status' => 'published', 'published_at' => now()]);
        $real = app(StudentAccessScope::class);
        $scope = Mockery::mock(StudentAccessScope::class)->makePartial();
        $scope->shouldReceive('forActiveRole')->andReturnUsing(fn ($organizationId, $user, $activeMembership) => $real->forActiveRole($organizationId, $user, $activeMembership));
        $scope->shouldReceive('lockForActiveRole')->once()->andReturnUsing(function ($organizationId, $user, $activeMembership, $studentId) use ($real, $guardianLink) {
            $guardianLink->update(['is_deceased' => true]);

            return $real->lockForActiveRole($organizationId, $user, $activeMembership, $studentId);
        });
        $this->app->instance(StudentAccessScope::class, $scope);

        $this->actingAs($guardian)->withHeaders(['X-Organization-ID' => $org->id, 'X-Organization-Role' => 'guardian'])->postJson('/api/assignments/'.$assignment->id.'/submit', ['student_id' => $student->id, 'body' => 'must not be accepted after guardian access is revoked'])->assertForbidden();
        $this->assertDatabaseMissing('assignment_submissions', ['assignment_id' => $assignment->id, 'student_id' => $student->id]);
        $this->assertDatabaseHas('family_guardians', ['id' => $guardianLink->id, 'is_deceased' => false]);
    }
}
