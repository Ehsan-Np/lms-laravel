<?php

namespace Tests\Feature;

use App\Models\Course;
use App\Models\CourseAssignment;
use App\Models\Organization;
use App\Models\OrganizationMembership;
use App\Models\Student;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;

class AssignmentAttachmentAccessTest extends TestCase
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

    public function test_assignment_file_is_bound_to_submission_and_only_student_or_course_manager_can_download(): void
    {
        Storage::fake('private');
        $org = Organization::create(['id' => (string) Str::ulid(), 'name' => 'School', 'slug' => 'file-'.Str::lower(Str::random(8)), 'type' => 'school', 'status' => 'active']);
        $otherOrg = Organization::create(['id' => (string) Str::ulid(), 'name' => 'Other file tenant', 'slug' => 'file-other-'.Str::lower(Str::random(8)), 'type' => 'school', 'status' => 'active']);
        $teacher = $this->user('Course teacher');
        $other = $this->user('Other teacher');
        $learner = $this->user('Learner');
        $this->member($org, $teacher, 'teacher');
        $this->member($org, $other, 'teacher');
        $this->member($org, $learner, 'student');
        $this->member($otherOrg, $learner, 'student');
        $student = Student::create(['id' => (string) Str::ulid(), 'organization_id' => $org->id, 'user_id' => $learner->id, 'student_number' => 'FILE-1', 'first_name' => 'Learner', 'last_name' => 'One', 'grade' => 'grade-7', 'registration_status' => 'active']);
        $course = Course::create(['id' => (string) Str::ulid(), 'organization_id' => $org->id, 'created_by' => $teacher->id, 'title' => 'Essay', 'audience' => ['grade-7'], 'status' => 'published']);
        $assignment = CourseAssignment::create(['id' => (string) Str::ulid(), 'course_id' => $course->id, 'created_by' => $teacher->id, 'title' => 'Attach file', 'points' => 10, 'status' => 'published']);
        $studentHeaders = ['X-Organization-ID' => $org->id, 'X-Organization-Role' => 'student'];
        $uploaded = $this->actingAs($learner)->withHeaders($studentHeaders)->post('/api/attachments', ['file' => UploadedFile::fake()->create('essay.pdf', 100, 'application/pdf')])->assertCreated();
        $attachmentId = $uploaded->json('id');
        $submitted = $this->actingAs($learner)->withHeaders($studentHeaders)->postJson('/api/assignments/'.$assignment->id.'/submit', ['attachments' => [$attachmentId]])->assertCreated();
        $this->assertDatabaseHas('attachments', ['id' => $attachmentId, 'assignment_submission_id' => $submitted->json('submission.id'), 'conversation_id' => null]);
        $this->actingAs($learner)->withHeaders($studentHeaders)->get('/api/attachments/'.$attachmentId)->assertOk();
        $this->actingAs($learner)->withHeaders(['X-Organization-ID' => $otherOrg->id, 'X-Organization-Role' => 'student'])->get('/api/attachments/'.$attachmentId)->assertNotFound();
        $this->actingAs($teacher)->withHeaders(['X-Organization-ID' => $org->id, 'X-Organization-Role' => 'teacher'])->get('/api/attachments/'.$attachmentId)->assertOk();
        $this->actingAs($other)->withHeaders(['X-Organization-ID' => $org->id, 'X-Organization-Role' => 'teacher'])->get('/api/attachments/'.$attachmentId)->assertForbidden();
    }
}
