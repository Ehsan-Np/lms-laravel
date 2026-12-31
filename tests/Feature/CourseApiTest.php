<?php

namespace Tests\Feature;

use App\Models\AssignmentSubmission;
use App\Models\Attachment;
use App\Models\BotConnection;
use App\Models\Course;
use App\Models\CourseAssignment;
use App\Models\CourseEnrollment;
use App\Models\CourseLesson;
use App\Models\CourseRevision;
use App\Models\Family;
use App\Models\FamilyGuardian;
use App\Models\LessonProgress;
use App\Models\Organization;
use App\Models\OrganizationMembership;
use App\Models\Student;
use App\Models\User;
use App\Services\AuditLogger;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Mockery\MockInterface;
use Tests\TestCase;

class CourseApiTest extends TestCase
{
    use RefreshDatabase;

    private function user(string $name): User
    {
        return User::create(['id' => (string) Str::ulid(), 'name' => $name, 'password' => 'long-test-password', 'status' => 'active', 'password_change_required' => false]);
    }

    private function organization(): Organization
    {
        return Organization::create(['id' => (string) Str::ulid(), 'name' => 'Test school', 'slug' => 'test-'.Str::lower(Str::random(8)), 'type' => 'school', 'status' => 'active']);
    }

    private function membership(Organization $organization, User $user, string $role): void
    {
        OrganizationMembership::create(['id' => (string) Str::ulid(), 'organization_id' => $organization->id, 'user_id' => $user->id, 'role_key' => $role, 'permissions' => [], 'status' => 'active']);
    }

    public function test_teacher_can_create_publish_and_student_can_complete_course_lesson(): void
    {
        $org = $this->organization();
        $teacher = $this->user('Teacher');
        $studentUser = $this->user('Student');
        $this->membership($org, $teacher, 'teacher');
        $this->membership($org, $studentUser, 'student');
        $student = Student::create(['id' => (string) Str::ulid(), 'organization_id' => $org->id, 'user_id' => $studentUser->id, 'student_number' => 'ST-1', 'first_name' => 'Student', 'last_name' => 'One', 'grade' => 'grade-7', 'registration_status' => 'active']);
        $headers = ['X-Organization-ID' => $org->id, 'X-Organization-Role' => 'teacher'];
        $created = $this->actingAs($teacher)->withHeaders($headers)->postJson('/api/courses', ['title' => 'Algebra', 'subject' => 'Math', 'audience' => ['grade-7'], 'lessons' => [['title' => 'Lesson 1', 'content_type' => 'text', 'body' => 'Introduction', 'is_published' => true]]])->assertCreated()->assertJsonPath('course.status', 'draft');
        $courseId = $created->json('course.id');
        $lessonId = $created->json('course.lessons.0.id');
        $this->actingAs($teacher)->withHeaders($headers)->postJson("/api/courses/{$courseId}/publish")->assertOk();
        $learnerHeaders = ['X-Organization-ID' => $org->id, 'X-Organization-Role' => 'student'];
        $this->actingAs($studentUser)->withHeaders($learnerHeaders)->getJson('/api/courses')->assertOk()->assertJsonFragment(['title' => 'Algebra']);
        $this->actingAs($studentUser)->withHeaders($learnerHeaders)->getJson("/api/courses/{$courseId}")->assertOk()->assertJsonPath('student.id', $student->id);
        $this->actingAs($studentUser)->withHeaders($learnerHeaders)->postJson("/api/courses/{$courseId}/lessons/{$lessonId}/progress", ['completed' => true])->assertOk()->assertJsonPath('lesson_id', $lessonId);
        $this->assertDatabaseHas('lesson_progress', ['lesson_id' => $lessonId, 'student_id' => $student->id]);
    }

    public function test_progress_upsert_reuses_the_unique_lesson_student_row_when_completion_is_reversed(): void
    {
        $org = $this->organization();
        $teacher = $this->user('Teacher');
        $studentUser = $this->user('Student');
        $this->membership($org, $teacher, 'teacher');
        $this->membership($org, $studentUser, 'student');
        $student = Student::create(['id' => (string) Str::ulid(), 'organization_id' => $org->id, 'user_id' => $studentUser->id, 'student_number' => 'ST-REVERSE', 'first_name' => 'Student', 'last_name' => 'One', 'grade' => 'grade-7', 'registration_status' => 'active']);
        $course = Course::create(['id' => (string) Str::ulid(), 'organization_id' => $org->id, 'created_by' => $teacher->id, 'title' => 'Progress upsert', 'audience' => ['grade-7'], 'status' => 'published']);
        $lesson = CourseLesson::create(['id' => (string) Str::ulid(), 'course_id' => $course->id, 'title' => 'Lesson', 'content_type' => 'text', 'body' => 'Content', 'position' => 1, 'is_published' => true]);
        $headers = ['X-Organization-ID' => $org->id, 'X-Organization-Role' => 'student'];
        $this->actingAs($studentUser)->withHeaders($headers)->postJson('/api/courses/'.$course->id.'/lessons/'.$lesson->id.'/progress', ['completed' => true])->assertOk()->assertJsonPath('completed_at', fn ($value) => is_string($value));
        $this->actingAs($studentUser)->withHeaders($headers)->postJson('/api/courses/'.$course->id.'/lessons/'.$lesson->id.'/progress', ['completed' => false])->assertOk()->assertJsonPath('completed_at', null);
        $this->assertSame(1, LessonProgress::where('lesson_id', $lesson->id)->where('student_id', $student->id)->count());
        $this->assertDatabaseHas('lesson_progress', ['lesson_id' => $lesson->id, 'student_id' => $student->id, 'completed_at' => null]);
    }

    public function test_progress_change_rolls_back_when_audit_recording_fails(): void
    {
        $org = $this->organization();
        $teacher = $this->user('Teacher');
        $studentUser = $this->user('Student');
        $this->membership($org, $teacher, 'teacher');
        $this->membership($org, $studentUser, 'student');
        $student = Student::create(['id' => (string) Str::ulid(), 'organization_id' => $org->id, 'user_id' => $studentUser->id, 'student_number' => 'ST-AUDIT', 'first_name' => 'Student', 'last_name' => 'One', 'grade' => 'grade-7', 'registration_status' => 'active']);
        $course = Course::create(['id' => (string) Str::ulid(), 'organization_id' => $org->id, 'created_by' => $teacher->id, 'title' => 'Audit atomicity', 'audience' => ['grade-7'], 'status' => 'published']);
        $lesson = CourseLesson::create(['id' => (string) Str::ulid(), 'course_id' => $course->id, 'title' => 'Lesson', 'content_type' => 'text', 'body' => 'Content', 'position' => 1, 'is_published' => true]);
        $this->mock(AuditLogger::class, fn (MockInterface $mock) => $mock->shouldReceive('record')->once()->andThrow(new \RuntimeException('audit unavailable')));
        $this->actingAs($studentUser)->withHeaders(['X-Organization-ID' => $org->id, 'X-Organization-Role' => 'student'])->postJson('/api/courses/'.$course->id.'/lessons/'.$lesson->id.'/progress', ['completed' => true])->assertServerError();
        $this->assertDatabaseMissing('lesson_progress', ['lesson_id' => $lesson->id, 'student_id' => $student->id]);
    }

    public function test_guardian_can_record_progress_for_an_accessible_child_but_not_for_another_student(): void
    {
        $org = $this->organization();
        $guardian = $this->user('Guardian');
        $this->membership($org, $guardian, 'guardian');
        $family = Family::create(['id' => (string) Str::ulid(), 'organization_id' => $org->id, 'created_by' => $guardian->id, 'title' => 'Learning family', 'registration_status' => 'approved']);
        FamilyGuardian::create(['id' => (string) Str::ulid(), 'family_id' => $family->id, 'user_id' => $guardian->id, 'name' => 'Guardian', 'relationship' => 'parent', 'is_primary' => true, 'is_deceased' => false, 'verification_status' => 'otp_verified']);
        $student = Student::create(['id' => (string) Str::ulid(), 'organization_id' => $org->id, 'family_id' => $family->id, 'student_number' => 'GUARDIAN-COURSE-1', 'first_name' => 'Child', 'last_name' => 'Learner', 'grade' => 'grade-7', 'registration_status' => 'active']);
        $sibling = Student::create(['id' => (string) Str::ulid(), 'organization_id' => $org->id, 'family_id' => $family->id, 'student_number' => 'GUARDIAN-COURSE-2', 'first_name' => 'Sibling', 'last_name' => 'Learner', 'grade' => 'grade-7', 'registration_status' => 'active']);
        BotConnection::create(['id' => (string) Str::ulid(), 'organization_id' => $org->id, 'user_id' => $guardian->id, 'platform' => 'telegram', 'external_chat_id' => 'guardian-course-chat', 'status' => 'active', 'connected_at' => now()]);
        $other = Student::create(['id' => (string) Str::ulid(), 'organization_id' => $org->id, 'student_number' => 'OTHER-COURSE-1', 'first_name' => 'Other', 'last_name' => 'Learner', 'grade' => 'grade-7', 'registration_status' => 'active']);
        $course = Course::create(['id' => (string) Str::ulid(), 'organization_id' => $org->id, 'created_by' => $guardian->id, 'title' => 'Family course', 'audience' => ['grade-7'], 'status' => 'published']);
        $lesson = CourseLesson::create(['id' => (string) Str::ulid(), 'course_id' => $course->id, 'title' => 'First lesson', 'content_type' => 'text', 'body' => 'Lesson body', 'position' => 1, 'is_published' => true]);
        $assignment = CourseAssignment::create(['id' => (string) Str::ulid(), 'course_id' => $course->id, 'created_by' => $guardian->id, 'title' => 'Sibling-safe assignment', 'points' => 10, 'status' => 'published', 'published_at' => now()]);
        AssignmentSubmission::create(['id' => (string) Str::ulid(), 'assignment_id' => $assignment->id, 'student_id' => $student->id, 'body' => 'Only the selected child response', 'submitted_at' => now()]);
        $headers = ['X-Organization-ID' => $org->id, 'X-Organization-Role' => 'guardian'];

        $this->actingAs($guardian)->withHeaders($headers)->getJson('/api/courses/'.$course->id)->assertUnprocessable();
        $this->actingAs($guardian)->withHeaders($headers)->getJson('/api/courses/'.$course->id.'?student_id=invalid')->assertUnprocessable();
        $this->actingAs($guardian)->withHeaders($headers)->getJson('/api/courses/'.$course->id.'?student_id='.$student->id)->assertOk()->assertJsonPath('student.id', $student->id);
        $this->actingAs($guardian)->withHeaders($headers)->getJson('/api/courses/'.$course->id.'/assignments')->assertUnprocessable();
        $this->actingAs($guardian)->withHeaders($headers)->getJson('/api/courses/'.$course->id.'/assignments?student_id=invalid')->assertUnprocessable();
        $this->actingAs($guardian)->withHeaders($headers)->getJson('/api/courses/'.$course->id.'/assignments?student_id='.$student->id)->assertOk()->assertJsonPath('student.id', $student->id)->assertJsonPath('data.0.my_submission.body', 'Only the selected child response');
        $this->actingAs($guardian)->withHeaders($headers)->postJson('/api/courses/'.$course->id.'/lessons/'.$lesson->id.'/progress', ['completed' => true, 'student_id' => $student->id])->assertOk()->assertJsonPath('lesson_id', $lesson->id);
        $this->assertDatabaseHas('lesson_progress', ['lesson_id' => $lesson->id, 'student_id' => $student->id]);
        $this->actingAs($guardian)->withHeaders($headers)->postJson('/api/courses/'.$course->id.'/lessons/'.$lesson->id.'/progress', ['completed' => true, 'student_id' => $other->id])->assertForbidden();
        $this->assertDatabaseMissing('lesson_progress', ['lesson_id' => $lesson->id, 'student_id' => $other->id]);
    }

    public function test_targeted_course_audience_identifiers_are_not_disclosed_to_learners(): void
    {
        $org = $this->organization();
        $teacher = $this->user('Teacher');
        $studentUser = $this->user('Targeted student');
        $otherUser = $this->user('Other targeted student');
        $this->membership($org, $teacher, 'teacher');
        $this->membership($org, $studentUser, 'student');
        $this->membership($org, $otherUser, 'student');
        $student = Student::create(['id' => (string) Str::ulid(), 'organization_id' => $org->id, 'user_id' => $studentUser->id, 'student_number' => 'AUDIENCE-1', 'first_name' => 'Targeted', 'last_name' => 'Learner', 'grade' => 'grade-7', 'registration_status' => 'active']);
        $other = Student::create(['id' => (string) Str::ulid(), 'organization_id' => $org->id, 'user_id' => $otherUser->id, 'student_number' => 'AUDIENCE-2', 'first_name' => 'Other', 'last_name' => 'Learner', 'grade' => 'grade-8', 'registration_status' => 'active']);
        $course = Course::create(['id' => (string) Str::ulid(), 'organization_id' => $org->id, 'created_by' => $teacher->id, 'title' => 'Individual course', 'audience' => [$student->id, $other->id], 'status' => 'published']);
        $headers = ['X-Organization-ID' => $org->id, 'X-Organization-Role' => 'student'];
        $this->actingAs($studentUser)->withHeaders($headers)->getJson('/api/courses')->assertOk()->assertJsonFragment(['title' => 'Individual course'])->assertJsonMissingPath('data.0.audience')->assertJsonMissing(['audience' => [$student->id, $other->id]]);
        $this->actingAs($studentUser)->withHeaders($headers)->getJson('/api/courses/'.$course->id)->assertOk()->assertJsonMissingPath('course.audience')->assertJsonMissing(['audience' => [$student->id, $other->id]]);
    }

    public function test_student_cannot_create_course(): void
    {
        $org = $this->organization();
        $student = $this->user('Student');
        $this->membership($org, $student, 'student');
        $this->actingAs($student)->withHeaders(['X-Organization-ID' => $org->id, 'X-Organization-Role' => 'student'])->postJson('/api/courses', ['title' => 'Unauthorized'])->assertForbidden();
    }

    public function test_courses_manage_can_manage_another_owners_course_without_teacher_role(): void
    {
        $org = $this->organization();
        $owner = $this->user('Course owner');
        $delegate = $this->user('Course delegate');
        $this->membership($org, $owner, 'teacher');
        $this->membership($org, $delegate, 'staff');
        $teacherHeaders = ['X-Organization-ID' => $org->id, 'X-Organization-Role' => 'teacher'];
        $staffHeaders = ['X-Organization-ID' => $org->id, 'X-Organization-Role' => 'staff'];
        $course = $this->actingAs($owner)->withHeaders($teacherHeaders)->postJson('/api/courses', ['title' => 'Managed course', 'lessons' => [['title' => 'Lesson', 'content_type' => 'text', 'body' => 'Body']]])->assertCreated()->json('course');
        $this->actingAs($delegate)->withHeaders($staffHeaders)->postJson('/api/courses/'.$course['id'].'/publish')->assertForbidden();
        OrganizationMembership::where('organization_id', $org->id)->where('user_id', $delegate->id)->firstOrFail()->update(['permissions' => ['courses.manage' => true]]);
        $this->actingAs($delegate)->withHeaders($staffHeaders)->postJson('/api/courses/'.$course['id'].'/publish')->assertOk()->assertJsonPath('course.status', 'published');
    }

    public function test_teacher_cannot_publish_another_teachers_course(): void
    {
        $org = $this->organization();
        $owner = $this->user('Owner');
        $other = $this->user('Other');
        $this->membership($org, $owner, 'teacher');
        $this->membership($org, $other, 'teacher');
        $course = Course::create(['id' => (string) Str::ulid(), 'organization_id' => $org->id, 'created_by' => $owner->id, 'title' => 'Owned course', 'audience' => [], 'status' => 'draft']);
        $this->actingAs($other)->withHeaders(['X-Organization-ID' => $org->id, 'X-Organization-Role' => 'teacher'])->postJson("/api/courses/{$course->id}/publish")->assertForbidden();
    }

    public function test_course_owner_can_edit_course_and_manage_lessons_but_published_course_cannot_be_deleted(): void
    {
        $org = $this->organization();
        $teacher = $this->user('Teacher');
        $this->membership($org, $teacher, 'teacher');
        $headers = ['X-Organization-ID' => $org->id, 'X-Organization-Role' => 'teacher'];
        $created = $this->actingAs($teacher)->withHeaders($headers)->postJson('/api/courses', ['title' => 'Draft course', 'lessons' => [['title' => 'Original lesson', 'content_type' => 'text', 'body' => 'Body']]])->assertCreated();
        $courseId = $created->json('course.id');
        $lessonId = $created->json('course.lessons.0.id');
        $this->actingAs($teacher)->withHeaders($headers)->patchJson('/api/courses/'.$courseId, ['title' => 'Revised course', 'audience' => ['grade-8']])->assertOk()->assertJsonPath('course.title', 'Revised course');
        $this->actingAs($teacher)->withHeaders($headers)->patchJson('/api/courses/'.$courseId.'/lessons/'.$lessonId, ['title' => 'Revised lesson'])->assertOk()->assertJsonPath('lesson.title', 'Revised lesson');
        $new = $this->actingAs($teacher)->withHeaders($headers)->postJson('/api/courses/'.$courseId.'/lessons', ['title' => 'Second lesson', 'content_type' => 'text', 'body' => 'More content'])->assertCreated();
        $newId = $new->json('lesson.id');
        $this->actingAs($teacher)->withHeaders($headers)->deleteJson('/api/courses/'.$courseId.'/lessons/'.$newId)->assertOk();
        $this->actingAs($teacher)->withHeaders($headers)->postJson('/api/courses/'.$courseId.'/publish')->assertOk();
        $this->actingAs($teacher)->withHeaders($headers)->deleteJson('/api/courses/'.$courseId)->assertStatus(409);
    }

    public function test_course_manager_can_read_aggregate_learning_progress(): void
    {
        $org = $this->organization();
        $teacher = $this->user('Teacher');
        $studentUser = $this->user('Student');
        $this->membership($org, $teacher, 'teacher');
        $this->membership($org, $studentUser, 'student');
        $student = Student::create(['id' => (string) Str::ulid(), 'organization_id' => $org->id, 'user_id' => $studentUser->id, 'student_number' => 'ST-ANA', 'first_name' => 'Ana', 'last_name' => 'Learner', 'grade' => 'grade-8', 'registration_status' => 'active']);
        $headers = ['X-Organization-ID' => $org->id, 'X-Organization-Role' => 'teacher'];
        $created = $this->actingAs($teacher)->withHeaders($headers)->postJson('/api/courses', ['title' => 'Progress course', 'lessons' => [['title' => 'Lesson A', 'content_type' => 'text', 'body' => 'A'], ['title' => 'Lesson B', 'content_type' => 'text', 'body' => 'B']]])->assertCreated();
        $course = $created->json('course.id');
        $lesson = $created->json('course.lessons.0.id');
        $this->actingAs($teacher)->withHeaders($headers)->postJson('/api/courses/'.$course.'/publish')->assertOk();
        $this->actingAs($teacher)->withHeaders($headers)->postJson('/api/courses/'.$course.'/enrollments', ['student_ids' => [$student->id]])->assertOk();
        $this->actingAs($studentUser)->withHeaders(['X-Organization-ID' => $org->id, 'X-Organization-Role' => 'student'])->postJson('/api/courses/'.$course.'/lessons/'.$lesson.'/progress', ['completed' => true])->assertOk();
        $foreignOrg = $this->organization();
        $foreignUser = $this->user('Foreign student');
        $foreignStudent = Student::create(['id' => (string) Str::ulid(), 'organization_id' => $foreignOrg->id, 'user_id' => $foreignUser->id, 'student_number' => 'FOREIGN-ANA', 'first_name' => 'Foreign', 'last_name' => 'Student', 'grade' => 'grade-8', 'registration_status' => 'active']);
        CourseEnrollment::create(['id' => (string) Str::ulid(), 'course_id' => $course, 'student_id' => $foreignStudent->id, 'status' => 'active', 'enrolled_by' => $teacher->id, 'enrolled_at' => now()]);
        LessonProgress::create(['id' => (string) Str::ulid(), 'lesson_id' => $lesson, 'student_id' => $foreignStudent->id, 'updated_by' => $teacher->id, 'completed_at' => now()]);
        $foreignAttachment = Attachment::create(['id' => (string) Str::ulid(), 'organization_id' => $foreignOrg->id, 'uploader_id' => $foreignUser->id, 'course_lesson_id' => $lesson, 'disk_path' => 'foreign-course-content/'.Str::ulid().'.pdf', 'original_name' => 'foreign.pdf', 'mime_type' => 'application/pdf', 'size_bytes' => 128]);
        $this->actingAs($teacher)->withHeaders($headers)->getJson('/api/courses/'.$course.'/analytics')->assertOk()->assertJsonPath('summary.active_enrollments', 1)->assertJsonPath('summary.published_lessons', 2)->assertJsonPath('summary.average_completion_percent', 50)->assertJsonMissing(['student_number' => 'FOREIGN-ANA'])->assertJsonMissing(['first_name' => 'Foreign']);
        $this->actingAs($teacher)->withHeaders($headers)->getJson('/api/courses/'.$course)->assertOk()->assertJsonCount(0, 'lessons.0.attachments')->assertJsonMissing(['id' => $foreignAttachment->id]);
        $this->actingAs($teacher)->withHeaders($headers)->patchJson('/api/courses/'.$course.'/lessons/'.$lesson, ['title' => 'Updated safely'])->assertOk();
        $snapshot = CourseRevision::where('course_id', $course)->latest('revision_number')->firstOrFail()->snapshot;
        $this->assertNotContains($foreignAttachment->id, $snapshot['lessons'][0]['attachments']);
    }

    public function test_course_and_lesson_changes_save_atomically_as_a_single_revision(): void
    {
        $org = $this->organization();
        $teacher = $this->user('Teacher');
        $this->membership($org, $teacher, 'teacher');
        $headers = ['X-Organization-ID' => $org->id, 'X-Organization-Role' => 'teacher'];
        $created = $this->actingAs($teacher)->withHeaders($headers)->postJson('/api/courses', ['title' => 'Atomic course', 'lessons' => [['title' => 'Original lesson', 'content_type' => 'text', 'body' => 'Before']]])->assertCreated();
        $courseId = $created->json('course.id');
        $lessonId = $created->json('course.lessons.0.id');
        $revisionCount = CourseRevision::where('course_id', $courseId)->count();
        $this->actingAs($teacher)->withHeaders($headers)->patchJson('/api/courses/'.$courseId, ['title' => 'Must roll back', 'lessons' => [['id' => (string) Str::ulid(), 'title' => 'Foreign lesson', 'content_type' => 'text']]])->assertUnprocessable();
        $this->assertDatabaseHas('courses', ['id' => $courseId, 'title' => 'Atomic course']);
        $this->assertDatabaseHas('course_lessons', ['id' => $lessonId, 'title' => 'Original lesson']);
        $this->assertSame($revisionCount, CourseRevision::where('course_id', $courseId)->count());
        $this->actingAs($teacher)->withHeaders($headers)->patchJson('/api/courses/'.$courseId, ['title' => 'Saved together', 'lessons' => [['id' => $lessonId, 'title' => 'Edited lesson', 'content_type' => 'text', 'body' => 'After'], ['title' => 'New lesson', 'content_type' => 'text', 'body' => 'New']]])->assertOk()->assertJsonPath('course.title', 'Saved together');
        $this->assertDatabaseHas('course_lessons', ['id' => $lessonId, 'title' => 'Edited lesson', 'position' => 1]);
        $this->assertDatabaseHas('course_lessons', ['course_id' => $courseId, 'title' => 'New lesson', 'position' => 2]);
        $this->assertSame($revisionCount + 1, CourseRevision::where('course_id', $courseId)->count());
    }

    public function test_course_content_is_scoped_to_organization(): void
    {
        $orgA = $this->organization();
        $orgB = $this->organization();
        $teacher = $this->user('Teacher');
        $this->membership($orgA, $teacher, 'teacher');
        $this->membership($orgB, $teacher, 'teacher');
        $course = Course::create(['id' => (string) Str::ulid(), 'organization_id' => $orgA->id, 'created_by' => $teacher->id, 'title' => 'Private school course', 'audience' => [], 'status' => 'published']);
        $headers = ['X-Organization-ID' => $orgB->id, 'X-Organization-Role' => 'teacher'];
        $this->actingAs($teacher)->withHeaders($headers)->getJson('/api/courses')->assertOk()->assertJsonMissing(['title' => 'Private school course']);
        $this->actingAs($teacher)->withHeaders($headers)->getJson('/api/courses/'.$course->id)->assertNotFound();
    }
}
