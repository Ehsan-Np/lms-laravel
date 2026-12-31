<?php

namespace Tests\Feature;

use App\Models\BotConnection;
use App\Models\Course;
use App\Models\CourseAssignment;
use App\Models\Family;
use App\Models\FamilyGuardian;
use App\Models\Organization;
use App\Models\OrganizationMembership;
use App\Models\Student;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

class MultiRoleLearningScopeTest extends TestCase
{
    use RefreshDatabase;

    private function user(string $name): User
    {
        return User::create(['id' => (string) Str::ulid(), 'name' => $name, 'password' => 'long-test-password', 'status' => 'active', 'password_change_required' => false]);
    }

    private function member(Organization $org, User $user, string $role): void
    {
        OrganizationMembership::create(['id' => (string) Str::ulid(), 'organization_id' => $org->id, 'user_id' => $user->id, 'role_key' => $role, 'permissions' => [], 'status' => 'active']);
    }

    public function test_course_assignment_report_and_calendar_scopes_follow_the_selected_membership_role(): void
    {
        $org = Organization::create(['id' => (string) Str::ulid(), 'name' => 'Role scope school', 'slug' => 'role-scope-'.Str::lower(Str::random(8)), 'type' => 'school', 'status' => 'active']);
        $actor = $this->user('Teacher, guardian and student');
        $owner = $this->user('Course owner');
        foreach (['student', 'guardian', 'teacher'] as $role) {
            $this->member($org, $actor, $role);
        }
        $this->member($org, $owner, 'teacher');
        $family = Family::create(['id' => (string) Str::ulid(), 'organization_id' => $org->id, 'created_by' => $actor->id, 'title' => 'Linked child family', 'registration_status' => 'approved']);
        FamilyGuardian::create(['id' => (string) Str::ulid(), 'family_id' => $family->id, 'user_id' => $actor->id, 'name' => 'Actor', 'relationship' => 'parent', 'is_primary' => true, 'is_deceased' => false, 'can_view_financials' => true, 'verification_status' => 'otp_verified']);
        BotConnection::create(['id' => (string) Str::ulid(), 'organization_id' => $org->id, 'user_id' => $actor->id, 'platform' => 'telegram', 'external_chat_id' => 'multi-role-'.Str::random(8), 'status' => 'active', 'connected_at' => now()]);
        $ownStudent = Student::create(['id' => (string) Str::ulid(), 'organization_id' => $org->id, 'user_id' => $actor->id, 'student_number' => 'ROLE-OWN-1', 'first_name' => 'Own', 'last_name' => 'Student', 'grade' => 'grade-7', 'registration_status' => 'active']);
        $child = Student::create(['id' => (string) Str::ulid(), 'organization_id' => $org->id, 'family_id' => $family->id, 'student_number' => 'ROLE-CHILD-1', 'first_name' => 'Linked', 'last_name' => 'Child', 'grade' => 'grade-8', 'registration_status' => 'active']);
        $ownCourse = Course::create(['id' => (string) Str::ulid(), 'organization_id' => $org->id, 'created_by' => $owner->id, 'title' => 'Own student course', 'audience' => [$ownStudent->id], 'status' => 'published', 'published_at' => now()]);
        $childCourse = Course::create(['id' => (string) Str::ulid(), 'organization_id' => $org->id, 'created_by' => $owner->id, 'title' => 'Guardian child course', 'audience' => [$child->id], 'status' => 'published', 'published_at' => now()]);
        $ownAssignment = CourseAssignment::create(['id' => (string) Str::ulid(), 'course_id' => $ownCourse->id, 'created_by' => $owner->id, 'title' => 'Own student deadline', 'points' => 10, 'due_at' => now()->addDays(5), 'status' => 'published', 'published_at' => now()]);
        $childAssignment = CourseAssignment::create(['id' => (string) Str::ulid(), 'course_id' => $childCourse->id, 'created_by' => $owner->id, 'title' => 'Child deadline', 'points' => 10, 'due_at' => now()->addDays(6), 'status' => 'published', 'published_at' => now()]);
        $from = now()->toDateString();
        $to = now()->addDays(30)->toDateString();

        $studentHeaders = ['X-Organization-ID' => $org->id, 'X-Organization-Role' => 'student'];
        $this->actingAs($actor)->withHeaders($studentHeaders)->getJson('/api/students')->assertOk()->assertJsonPath('total', 1)->assertJsonPath('data.0.id', $ownStudent->id);
        $this->actingAs($actor)->withHeaders($studentHeaders)->getJson('/api/courses')->assertOk()->assertJsonFragment(['title' => 'Own student course'])->assertJsonMissing(['title' => 'Guardian child course']);
        $this->actingAs($actor)->withHeaders($studentHeaders)->getJson('/api/courses/'.$childCourse->id)->assertNotFound();
        $this->actingAs($actor)->withHeaders($studentHeaders)->getJson('/api/courses/'.$ownCourse->id.'/assignments')->assertOk()->assertJsonFragment(['title' => 'Own student deadline']);
        $this->actingAs($actor)->withHeaders($studentHeaders)->getJson('/api/courses/'.$childCourse->id.'/assignments')->assertForbidden();
        $this->actingAs($actor)->withHeaders($studentHeaders)->postJson('/api/assignments/'.$childAssignment->id.'/submit', ['student_id' => $child->id, 'body' => 'must remain inaccessible'])->assertForbidden();
        $this->actingAs($actor)->withHeaders($studentHeaders)->getJson('/api/reports/options?resource=students')->assertOk()->assertJsonPath('total', 1)->assertJsonPath('data.0.id', $ownStudent->id);
        $this->actingAs($actor)->withHeaders($studentHeaders)->getJson('/api/reports/options?resource=courses')->assertOk()->assertJsonPath('total', 1)->assertJsonPath('data.0.id', $ownCourse->id);
        $studentEvents = $this->actingAs($actor)->withHeaders($studentHeaders)->getJson('/api/calendar?from='.$from.'&to='.$to)->assertOk()->json('data');
        $this->assertContains('Own student deadline', array_column($studentEvents, 'title'));
        $this->assertNotContains('Child deadline', array_column($studentEvents, 'title'));

        $guardianHeaders = ['X-Organization-ID' => $org->id, 'X-Organization-Role' => 'guardian'];
        $this->actingAs($actor)->withHeaders($guardianHeaders)->getJson('/api/students')->assertOk()->assertJsonPath('total', 1)->assertJsonPath('data.0.id', $child->id);
        $this->actingAs($actor)->withHeaders($guardianHeaders)->getJson('/api/courses')->assertOk()->assertJsonMissing(['title' => 'Own student course'])->assertJsonFragment(['title' => 'Guardian child course']);
        $this->actingAs($actor)->withHeaders($guardianHeaders)->getJson('/api/courses/'.$ownCourse->id)->assertNotFound();
        $this->actingAs($actor)->withHeaders($guardianHeaders)->getJson('/api/courses/'.$childCourse->id.'/assignments')->assertOk()->assertJsonFragment(['title' => 'Child deadline']);
        $this->actingAs($actor)->withHeaders($guardianHeaders)->getJson('/api/courses/'.$ownCourse->id.'/assignments')->assertForbidden();
        $this->actingAs($actor)->withHeaders($guardianHeaders)->getJson('/api/reports/options?resource=students')->assertOk()->assertJsonPath('total', 1)->assertJsonPath('data.0.id', $child->id);
        $this->actingAs($actor)->withHeaders($guardianHeaders)->getJson('/api/reports/options?resource=courses')->assertOk()->assertJsonPath('total', 1)->assertJsonPath('data.0.id', $childCourse->id);
        $guardianEvents = $this->actingAs($actor)->withHeaders($guardianHeaders)->getJson('/api/calendar?from='.$from.'&to='.$to)->assertOk()->json('data');
        $this->assertContains('Child deadline', array_column($guardianEvents, 'title'));
        $this->assertNotContains('Own student deadline', array_column($guardianEvents, 'title'));

        $teacherHeaders = ['X-Organization-ID' => $org->id, 'X-Organization-Role' => 'teacher'];
        $this->actingAs($actor)->withHeaders($teacherHeaders)->getJson('/api/courses')->assertOk()->assertJsonMissing(['title' => 'Own student course'])->assertJsonMissing(['title' => 'Guardian child course']);
        $this->actingAs($actor)->withHeaders($teacherHeaders)->getJson('/api/courses/'.$childCourse->id.'/assignments')->assertForbidden();
        $this->actingAs($actor)->withHeaders($teacherHeaders)->getJson('/api/reports/options?resource=courses')->assertOk()->assertJsonPath('total', 0);
        $teacherEvents = $this->actingAs($actor)->withHeaders($teacherHeaders)->getJson('/api/calendar?from='.$from.'&to='.$to)->assertOk()->json('data');
        $this->assertNotContains('Own student deadline', array_column($teacherEvents, 'title'));
        $this->assertNotContains('Child deadline', array_column($teacherEvents, 'title'));
    }
}
