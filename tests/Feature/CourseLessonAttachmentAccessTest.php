<?php

namespace Tests\Feature;

use App\Models\Attachment;
use App\Models\Course;
use App\Models\CourseLesson;
use App\Models\Organization;
use App\Models\OrganizationMembership;
use App\Models\Student;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;

class CourseLessonAttachmentAccessTest extends TestCase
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

    public function test_private_lesson_file_is_visible_only_to_course_audience_and_authorized_manager(): void
    {
        Storage::fake('private');
        $org = Organization::create(['id' => (string) Str::ulid(), 'name' => 'School', 'slug' => 'lesson-file-'.Str::lower(Str::random(7)), 'type' => 'school', 'status' => 'active']);
        $otherOrg = Organization::create(['id' => (string) Str::ulid(), 'name' => 'Other school', 'slug' => 'lesson-file-other-'.Str::lower(Str::random(7)), 'type' => 'school', 'status' => 'active']);
        $teacher = $this->user('Course teacher');
        $other = $this->user('Other teacher');
        $learner = $this->user('Learner');
        $outsider = $this->user('Outsider');
        foreach ([[$teacher, 'teacher'], [$other, 'teacher'], [$learner, 'student'], [$outsider, 'student']] as [$user,$role]) {
            $this->member($org, $user, $role);
        }$this->member($otherOrg, $learner, 'student');
        $visible = Student::create(['id' => (string) Str::ulid(), 'organization_id' => $org->id, 'user_id' => $learner->id, 'student_number' => 'LF-1', 'first_name' => 'Learner', 'last_name' => 'One', 'grade' => 'grade-7', 'registration_status' => 'active']);
        Student::create(['id' => (string) Str::ulid(), 'organization_id' => $org->id, 'user_id' => $outsider->id, 'student_number' => 'LF-2', 'first_name' => 'Outside', 'last_name' => 'Student', 'grade' => 'grade-8', 'registration_status' => 'active']);
        $course = Course::create(['id' => (string) Str::ulid(), 'organization_id' => $org->id, 'created_by' => $teacher->id, 'title' => 'Reader', 'audience' => ['grade-7'], 'status' => 'published']);
        $lesson = CourseLesson::create(['id' => (string) Str::ulid(), 'course_id' => $course->id, 'title' => 'Handout', 'content_type' => 'text', 'body' => 'Read this.', 'position' => 1, 'is_published' => true]);
        $managerHeaders = ['X-Organization-ID' => $org->id, 'X-Organization-Role' => 'teacher'];
        $file = $this->actingAs($teacher)->withHeaders($managerHeaders)->post('/api/courses/'.$course->id.'/lessons/'.$lesson->id.'/attachments', ['file' => UploadedFile::fake()->create('handout.pdf', 100, 'application/pdf')])->assertCreated();
        $attachmentId = $file->json('id');
        $this->assertDatabaseHas('attachments', ['id' => $attachmentId, 'course_lesson_id' => $lesson->id, 'assignment_submission_id' => null, 'conversation_id' => null]);
        $learnerHeaders = ['X-Organization-ID' => $org->id, 'X-Organization-Role' => 'student'];
        $this->actingAs($learner)->withHeaders($learnerHeaders)->get('/api/attachments/'.$attachmentId)->assertOk();
        $this->actingAs($learner)->withHeaders(['X-Organization-ID' => $otherOrg->id, 'X-Organization-Role' => 'student'])->get('/api/attachments/'.$attachmentId)->assertNotFound();
        $this->actingAs($outsider)->withHeaders($learnerHeaders)->get('/api/attachments/'.$attachmentId)->assertForbidden();
        $this->actingAs($other)->withHeaders($managerHeaders)->get('/api/attachments/'.$attachmentId)->assertForbidden();
        $this->actingAs($teacher)->withHeaders($managerHeaders)->getJson('/api/courses/'.$course->id)->assertOk()->assertJsonPath('lessons.0.attachments.0.id', $attachmentId);
        $this->actingAs($learner)->withHeaders($learnerHeaders)->getJson('/api/courses/'.$course->id)->assertOk()->assertJsonPath('lessons.0.attachments.0.id', $attachmentId);
        $history = $this->actingAs($teacher)->withHeaders($managerHeaders)->getJson('/api/courses/'.$course->id.'/revisions')->assertOk();
        $attachmentRevision = $history->json('data.0.id');
        $this->assertContains($attachmentId, $history->json('data.0.snapshot.lessons.0.attachments'));
        $attachment = Attachment::findOrFail($attachmentId);
        Storage::disk('private')->assertExists($attachment->disk_path);
        $this->actingAs($other)->withHeaders($managerHeaders)->deleteJson('/api/courses/'.$course->id.'/lessons/'.$lesson->id.'/attachments/'.$attachmentId)->assertForbidden();
        $this->actingAs($teacher)->withHeaders($managerHeaders)->deleteJson('/api/courses/'.$course->id.'/lessons/'.$lesson->id.'/attachments/'.$attachmentId)->assertOk();
        $this->assertSoftDeleted('attachments', ['id' => $attachmentId]);
        Storage::disk('private')->assertExists($attachment->disk_path);
        $this->actingAs($teacher)->withHeaders($managerHeaders)->postJson('/api/courses/'.$course->id.'/revisions/'.$attachmentRevision.'/restore')->assertOk();
        $this->assertDatabaseHas('attachments', ['id' => $attachmentId, 'deleted_at' => null]);
        $this->actingAs($learner)->withHeaders($learnerHeaders)->get('/api/attachments/'.$attachmentId)->assertOk();
    }
}
