<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\AssignmentSubmission;
use App\Models\Attachment;
use App\Models\Course;
use App\Models\CourseAssignment;
use App\Models\CourseEnrollment;
use App\Models\Student;
use App\Services\AuditLogger;
use App\Services\NotificationDispatcher;
use App\Services\StudentAccessScope;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class AssignmentController extends Controller
{
    public function index(Request $request, string $courseId)
    {
        $filters = $request->validate(['student_id' => 'sometimes|nullable|ulid']);
        $org = $request->attributes->get('organization');
        $course = Course::where('organization_id', $org->id)->whereKey($courseId)->firstOrFail();
        $managed = $this->canManageCourse($request, $course);
        $students = $this->accessibleStudents($request);
        abort_unless($managed || $course->status === 'published', 404);
        $student = null;
        if (! $managed) {
            $requested = $filters['student_id'] ?? null;
            $student = $requested ? $students->firstWhere('id', $requested) : ($students->count() === 1 ? $students->first() : null);
            if (! $requested && $students->count() > 1) {
                abort(422, 'برای مشاهده‌ی تکلیف‌ها، دانش‌آموز موردنظر را مشخص کنید.');
            }abort_unless($student && $this->canAccessCourse($course, $student), 403, 'دانش‌آموز برای این دوره مجاز نیست.');
        }
        $query = CourseAssignment::where('course_id', $course->id);
        if (! $managed) {
            $query->where('status', 'published');
        }
        $assignments = $query->withCount(['submissions' => fn ($submissions) => $submissions->whereHas('student', fn ($learner) => $learner->where('organization_id', $org->id))])->orderBy('due_at')->orderBy('created_at')->get();
        $my = $student ? AssignmentSubmission::where('student_id', $student->id)->whereIn('assignment_id', $assignments->pluck('id'))->with(['attachments' => fn ($files) => $files->where('organization_id', $org->id)->select(['id', 'organization_id', 'assignment_submission_id', 'original_name', 'mime_type', 'size_bytes'])])->get()->keyBy('assignment_id') : collect();

        return response()->json(['course_id' => $course->id, 'student' => $student?->only(['id', 'first_name', 'last_name', 'grade']), 'data' => $assignments->map(function ($assignment) use ($managed, $my) {
            $submission = $my->get($assignment->id);

            return ['id' => $assignment->id, 'title' => $assignment->title, 'instructions' => $assignment->instructions, 'points' => $assignment->points, 'due_at' => $assignment->due_at, 'allow_late' => $assignment->allow_late, 'status' => $assignment->status, 'published_at' => $assignment->published_at, 'submissions_count' => $managed ? $assignment->submissions_count : null, 'my_submission' => $submission ? ['id' => $submission->id, 'body' => $submission->body, 'submitted_at' => $submission->submitted_at, 'score' => $submission->score, 'feedback' => $submission->feedback, 'graded_at' => $submission->graded_at, 'attachments' => $submission->attachments->map(fn ($file) => ['id' => $file->id, 'name' => $file->original_name, 'mime' => $file->mime_type, 'size' => $file->size_bytes])] : null];
        })]);
    }

    public function create(Request $request, string $courseId, AuditLogger $audit)
    {
        $course = $this->managedCourse($request, $courseId);
        $data = $request->validate(['title' => 'required|string|max:200', 'instructions' => 'nullable|string|max:20000', 'points' => 'required|numeric|min:0.01|max:100000', 'due_at' => 'nullable|date|after:now', 'allow_late' => 'sometimes|boolean']);
        $assignment = CourseAssignment::create(['id' => (string) Str::ulid(), 'course_id' => $course->id, 'created_by' => $request->user()->id, 'title' => $data['title'], 'instructions' => $data['instructions'] ?? null, 'points' => $data['points'], 'due_at' => $data['due_at'] ?? null, 'allow_late' => $data['allow_late'] ?? false, 'status' => 'draft']);
        $audit->record('course.assignment_created', $course->organization_id, $assignment, ['course_id' => $course->id]);

        return response()->json(['assignment' => $assignment], 201);
    }

    public function update(Request $request, string $courseId, string $assignmentId, AuditLogger $audit)
    {
        $course = $this->managedCourse($request, $courseId);
        $assignment = CourseAssignment::where('course_id', $course->id)->whereKey($assignmentId)->firstOrFail();
        abort_unless($assignment->status === 'draft', 409, 'فقط تکلیف پیش‌نویس قابل ویرایش است.');
        $data = $request->validate(['title' => 'sometimes|required|string|max:200', 'instructions' => 'sometimes|nullable|string|max:20000', 'points' => 'sometimes|required|numeric|min:0.01|max:100000', 'due_at' => 'sometimes|nullable|date', 'allow_late' => 'sometimes|boolean']);
        $assignment->update($data);
        $audit->record('course.assignment_updated', $course->organization_id, $assignment, ['changed_fields' => array_keys($data)]);

        return response()->json(['assignment' => $assignment->fresh()]);
    }

    public function publish(Request $request, string $courseId, string $assignmentId, AuditLogger $audit)
    {
        $course = $this->managedCourse($request, $courseId);
        abort_unless($course->status === 'published', 409, 'ابتدا دوره را منتشر کنید.');
        $assignment = CourseAssignment::where('course_id', $course->id)->whereKey($assignmentId)->firstOrFail();
        abort_unless($assignment->status === 'draft', 409, 'این تکلیف قبلاً منتشر شده است.');
        $assignment->update(['status' => 'published', 'published_at' => now()]);
        $audit->record('course.assignment_published', $course->organization_id, $assignment, ['course_id' => $course->id]);

        return response()->json(['assignment' => $assignment->fresh()]);
    }

    public function delete(Request $request, string $courseId, string $assignmentId, AuditLogger $audit)
    {
        $course = $this->managedCourse($request, $courseId);
        $assignment = CourseAssignment::where('course_id', $course->id)->whereKey($assignmentId)->firstOrFail();
        abort_unless($assignment->status === 'draft' && ! $assignment->submissions()->whereHas('student', fn ($student) => $student->where('organization_id', $course->organization_id))->exists(), 409, 'فقط تکلیف پیش‌نویس بدون ارسال قابل حذف است.');
        $assignment->delete();
        $audit->record('course.assignment_deleted', $course->organization_id, $assignment);

        return response()->json(['status' => 'deleted']);
    }

    public function submit(Request $request, string $assignmentId, AuditLogger $audit, NotificationDispatcher $notifications)
    {
        $org = $request->attributes->get('organization');
        $data = $request->validate(['student_id' => 'nullable|ulid', 'body' => 'nullable|string|max:30000', 'attachments' => 'sometimes|array|max:5', 'attachments.*' => 'required|ulid|distinct']);
        abort_unless(trim((string) ($data['body'] ?? '')) !== '' || ! empty($data['attachments']), 422, 'پاسخ متنی یا دست‌کم یک پیوست لازم است.');
        $assignment = CourseAssignment::whereKey($assignmentId)->where('status', 'published')->whereHas('course', fn ($q) => $q->where('organization_id', $org->id)->where('status', 'published'))->with('course')->firstOrFail();
        abort_unless($assignment->course->organization_id === $org->id && $assignment->course->status === 'published', 404);
        $students = $this->accessibleStudents($request);
        $studentId = $data['student_id'] ?? ($students->count() === 1 ? $students->first()->id : null);
        $student = $studentId ? $students->firstWhere('id', $studentId) : null;
        abort_unless($student && $this->canAccessCourse($assignment->course, $student), 403, 'دانش‌آموز برای این دوره مجاز نیست.');
        if ($assignment->due_at && now()->greaterThan($assignment->due_at) && ! $assignment->allow_late) {
            abort(409, 'مهلت ارسال این تکلیف پایان یافته است.');
        }
        $submission = DB::transaction(function () use ($assignment, $student, $data, $request, $org, $audit) {
            $course = Course::where('organization_id', $org->id)->whereKey($assignment->course_id)->where('status', 'published')->lockForUpdate()->firstOrFail();
            $locked = CourseAssignment::where('course_id', $course->id)->whereKey($assignment->id)->where('status', 'published')->lockForUpdate()->firstOrFail();
            $lockedStudent = app(StudentAccessScope::class)->lockForActiveRole($org->id, $request->user(), $request->attributes->get('membership'), $student->id);
            abort_unless($lockedStudent && $this->canAccessCourse($course, $lockedStudent), 403, 'دسترسی دانش‌آموز به این دوره تغییر کرده است.');
            if ($locked->due_at && now()->greaterThan($locked->due_at) && ! $locked->allow_late) {
                abort(409, 'مهلت ارسال این تکلیف پایان یافته است.');
            }
            $existing = AssignmentSubmission::where('assignment_id', $locked->id)->where('student_id', $lockedStudent->id)->lockForUpdate()->first();
            abort_if($existing?->graded_at, 409, 'پس از نمره‌دهی، ارسال دوباره بسته است.');
            $newIds = $data['attachments'] ?? [];
            $files = collect();
            if ($newIds) {
                $files = Attachment::where('organization_id', $org->id)->where('uploader_id', $request->user()->id)->whereNull('conversation_id')->whereNull('assignment_submission_id')->whereNull('course_lesson_id')->whereIn('id', $newIds)->lockForUpdate()->get();
                abort_unless($files->count() === count($newIds), 422, 'پیوست نامعتبر یا متعلق به حساب دیگری است.');
            }
            abort_if(($existing ? $existing->attachments()->where('organization_id', $org->id)->count() : 0) + $files->count() > 5, 422, 'هر پاسخ حداکثر پنج پیوست می‌تواند داشته باشد.');
            if ($existing) {
                $existing->update(['body' => $data['body'] ?? null, 'submitted_at' => now()]);
                $submission = $existing->fresh();
            } else {
                $submission = AssignmentSubmission::create(['id' => (string) Str::ulid(), 'assignment_id' => $locked->id, 'student_id' => $lockedStudent->id, 'body' => $data['body'] ?? null, 'submitted_at' => now()]);
            }
            if ($files->isNotEmpty()) {
                Attachment::where('organization_id', $org->id)->whereIn('id', $files->pluck('id'))->update(['assignment_submission_id' => $submission->id]);
            }
            $submission = $submission->load(['attachments' => fn ($attachments) => $attachments->where('organization_id', $org->id)]);
            $audit->record('course.assignment_submitted', $org->id, $submission, ['assignment_id' => $locked->id, 'student_id' => $lockedStudent->id]);

            return $submission;
        }, 3);
        if ($assignment->creator && $assignment->creator->isActive()) {
            try {
                $notifications->notify($assignment->creator, $org, 'assignment.submitted', 'پاسخ تکلیف دریافت شد', $student->first_name.' '.$student->last_name.' پاسخ تکلیف «'.$assignment->title.'» را فرستاد.', ['assignment_id' => $assignment->id, 'submission_id' => $submission->id], 'user');
            } catch (\Throwable $e) {
                logger()->warning('Assignment notification failed', ['assignment_id' => $assignment->id, 'exception' => get_class($e)]);
            }
        }

        return response()->json(['submission' => ['id' => $submission->id, 'body' => $submission->body, 'submitted_at' => $submission->submitted_at, 'attachments' => $submission->attachments->map(fn ($file) => ['id' => $file->id, 'name' => $file->original_name, 'mime' => $file->mime_type, 'size' => $file->size_bytes])]], 201);
    }

    public function submissions(Request $request, string $courseId, string $assignmentId)
    {
        $course = $this->managedCourse($request, $courseId);
        $assignment = CourseAssignment::where('course_id', $course->id)->whereKey($assignmentId)->firstOrFail();
        $page = $assignment->submissions()->whereHas('student', fn ($student) => $student->where('organization_id', $course->organization_id))->with(['student' => fn ($student) => $student->where('organization_id', $course->organization_id)->select(['id', 'organization_id', 'first_name', 'last_name', 'student_number', 'grade']), 'attachments' => fn ($attachments) => $attachments->where('organization_id', $course->organization_id)->select(['id', 'organization_id', 'assignment_submission_id', 'original_name', 'mime_type', 'size_bytes'])])->latest('submitted_at')->paginate(100);
        $page->getCollection()->transform(fn ($submission) => ['id' => $submission->id, 'body' => $submission->body, 'submitted_at' => $submission->submitted_at, 'score' => $submission->score, 'feedback' => $submission->feedback, 'graded_at' => $submission->graded_at, 'student' => $submission->student?->only(['id', 'first_name', 'last_name', 'student_number', 'grade']), 'attachments' => $submission->attachments->map(fn ($file) => ['id' => $file->id, 'name' => $file->original_name, 'mime' => $file->mime_type, 'size' => $file->size_bytes])]);

        return response()->json(['assignment' => ['id' => $assignment->id, 'title' => $assignment->title, 'points' => $assignment->points], 'data' => $page]);
    }

    public function grade(Request $request, string $submissionId, AuditLogger $audit)
    {
        $org = $request->attributes->get('organization');
        $data = $request->validate(['score' => 'required|numeric|min:0', 'feedback' => 'nullable|string|max:5000']);
        $submission = DB::transaction(function () use ($request, $submissionId, $org, $data, $audit) {
            $submission = AssignmentSubmission::whereKey($submissionId)
                ->whereHas('assignment.course', fn ($query) => $query->where('organization_id', $org->id))
                ->whereHas('student', fn ($student) => $student->where('organization_id', $org->id))
                ->with('assignment.course')
                ->lockForUpdate()
                ->firstOrFail();
            $course = Course::where('organization_id', $org->id)
                ->whereKey($submission->assignment->course_id)
                ->lockForUpdate()
                ->firstOrFail();
            $assignment = CourseAssignment::where('course_id', $course->id)
                ->whereKey($submission->assignment_id)
                ->lockForUpdate()
                ->firstOrFail();
            $this->authorizeCourseManager($request, $course);
            abort_unless($submission->submitted_at, 409, 'این تکلیف هنوز ارسال نشده است.');
            abort_if((float) $data['score'] > (float) $assignment->points, 422, 'نمره از سقف امتیاز تکلیف بیشتر است.');
            $submission->update([
                'score' => $data['score'],
                'feedback' => $data['feedback'] ?? null,
                'graded_by' => $request->user()->id,
                'graded_at' => now(),
            ]);
            $graded = $submission->fresh()->load('assignment.course');
            $audit->record('course.assignment_graded', $org->id, $graded, [
                'assignment_id' => $graded->assignment_id,
                'student_id' => $graded->student_id,
                'score' => $data['score'],
            ]);

            return $graded;
        }, 3);

        return response()->json(['submission' => $submission]);
    }

    private function managedCourse(Request $request, string $courseId): Course
    {
        $course = Course::where('organization_id', $request->attributes->get('organization')->id)->whereKey($courseId)->firstOrFail();
        $this->authorizeCourseManager($request, $course);

        return $course;
    }

    private function authorizeCourseManager(Request $request, Course $course): void
    {
        abort_unless($this->canManageCourse($request, $course), 403, 'مدیریت این دوره مجاز نیست.');
    }

    private function canManageCourse(Request $request, Course $course): bool
    {
        $membership = $request->attributes->get('membership');

        return $request->user()->is_platform_admin || in_array($membership?->role_key, ['organization_admin', 'school_manager'], true) || ($membership?->hasPermission('courses.manage') ?? false) || ($membership?->role_key === 'teacher' && $course->created_by === $request->user()->id);
    }

    private function accessibleStudents(Request $request)
    {
        $org = $request->attributes->get('organization');

        return app(StudentAccessScope::class)->forActiveRole($org->id, $request->user(), $request->attributes->get('membership'))->get();
    }

    private function canAccessCourse(Course $course, Student $student): bool
    {
        if ($course->status !== 'published') {
            return false;
        }$audience = $course->audience ?? [];

        return empty($audience) || in_array($student->id, $audience, true) || in_array($student->grade, $audience, true) || CourseEnrollment::where('course_id', $course->id)->where('student_id', $student->id)->where('status', 'active')->exists();
    }
}
