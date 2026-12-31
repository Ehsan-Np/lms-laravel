<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\AssignmentSubmission;
use App\Models\Attachment;
use App\Models\Course;
use App\Models\CourseAssignment;
use App\Models\CourseEnrollment;
use App\Models\CourseLesson;
use App\Models\CourseRevision;
use App\Models\LessonProgress;
use App\Models\Student;
use App\Services\AuditLogger;
use App\Services\CourseRevisionRecorder;
use App\Services\StudentAccessScope;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

class CourseController extends Controller
{
    public function index(Request $request)
    {
        $org = $request->attributes->get('organization');
        $user = $request->user();
        $staff = $this->canManage($request);
        $query = Course::where('organization_id', $org->id)->withCount(['lessons' => fn ($q) => $staff ? $q : $q->where('is_published', true)])->with('creator:id,name')->latest();
        $membership = $request->attributes->get('membership');
        if ($membership?->role_key === 'teacher' && ! $request->user()->is_platform_admin && ! ($membership?->hasPermission('courses.manage') ?? false)) {
            $query->where('created_by', $user->id);
        }
        if (! $staff) {
            $studentIds = app(StudentAccessScope::class)->forActiveRole($org->id, $user, $request->attributes->get('membership'))->pluck('id');
            if ($studentIds->isEmpty()) {
                return Course::where('organization_id', $org->id)->whereRaw('1 = 0')->paginate(30);
            }
            $grades = Student::where('organization_id', $org->id)->whereIn('id', $studentIds)->pluck('grade')->filter()->unique()->values();
            $query->where('status', 'published')->where(function ($q) use ($grades, $studentIds) {
                $q->whereNull('audience')->orWhereJsonLength('audience', 0);
                foreach ($grades as $grade) {
                    $q->orWhereJsonContains('audience', $grade);
                }foreach ($studentIds as $studentId) {
                    $q->orWhereJsonContains('audience', $studentId);
                }if ($studentIds->isNotEmpty()) {
                    $q->orWhereHas('enrollments', fn ($e) => $e->whereIn('student_id', $studentIds)->where('status', 'active'));
                }
            });
        }
        $page = $query->paginate(30);
        if (! $staff) {
            $page->getCollection()->each(fn (Course $course) => $course->makeHidden('audience'));
        }

        return $page;
    }

    public function show(Request $request, string $courseId)
    {
        $filters = $request->validate(['student_id' => 'sometimes|nullable|ulid']);
        $org = $request->attributes->get('organization');
        $course = Course::where('organization_id', $org->id)->whereKey($courseId)->firstOrFail();
        $staff = $this->canManageCourse($request, $course);
        $students = $this->accessibleStudents($request);
        abort_unless($staff || $this->canAccessCourse($course, $students), 404);
        $studentId = null;
        if (! $staff && $students->isNotEmpty()) {
            $requested = $filters['student_id'] ?? null;
            $student = $requested ? $students->firstWhere('id', $requested) : ($students->count() === 1 ? $students->first() : null);
            if (! $requested && $students->count() > 1) {
                abort(422, 'برای مشاهده‌ی دوره، دانش‌آموز موردنظر را مشخص کنید.');
            }
            abort_unless($student, 403, 'دانش‌آموز انتخاب‌شده به این خانواده تعلق ندارد.');
            $studentId = $student->id;
        }
        $course->load(['lessons' => fn ($q) => ($staff ? $q : $q->where('is_published', true))->with(['attachments' => fn ($attachments) => $attachments->where('organization_id', $org->id)->select(['id', 'organization_id', 'course_lesson_id', 'original_name', 'mime_type', 'size_bytes'])])]);
        if (! $staff) {
            $course->makeHidden('audience');
        }
        $progress = $studentId ? LessonProgress::where('student_id', $studentId)->whereHas('student', fn ($student) => $student->where('organization_id', $org->id))->whereIn('lesson_id', $course->lessons->pluck('id'))->whereHas('lesson', fn ($lesson) => $lesson->where('course_id', $course->id))->get()->keyBy('lesson_id') : collect();

        return response()->json(['course' => $course, 'student' => $studentId ? $students->firstWhere('id', $studentId)->only(['id', 'first_name', 'last_name', 'grade']) : null, 'lessons' => $course->lessons->map(fn ($lesson) => ['id' => $lesson->id, 'title' => $lesson->title, 'body' => $lesson->body, 'content_type' => $lesson->content_type, 'resource_url' => $lesson->resource_url, 'position' => $lesson->position, 'is_published' => $lesson->is_published, 'completed_at' => $progress->get($lesson->id)?->completed_at, 'attachments' => $lesson->attachments->map(fn ($file) => ['id' => $file->id, 'name' => $file->original_name, 'mime' => $file->mime_type, 'size' => $file->size_bytes])->values()])]);
    }

    public function create(Request $request, AuditLogger $audit, CourseRevisionRecorder $revisions)
    {
        $this->authorizeManager($request);
        $org = $request->attributes->get('organization');
        $data = $request->validate(['title' => 'required|string|max:200', 'description' => 'nullable|string|max:10000', 'subject' => 'nullable|string|max:120', 'audience' => 'sometimes|array|max:300', 'audience.*' => 'string|max:100', 'lessons' => 'sometimes|array|max:200', 'lessons.*.title' => 'required|string|max:200', 'lessons.*.body' => 'nullable|string|max:30000', 'lessons.*.content_type' => 'required|in:text,video', 'lessons.*.resource_url' => 'nullable|required_if:lessons.*.content_type,video|url|starts_with:https://', 'lessons.*.is_published' => 'sometimes|boolean']);
        $course = DB::transaction(function () use ($data, $org, $request, $revisions) {
            $course = Course::create(['id' => (string) Str::ulid(), 'organization_id' => $org->id, 'created_by' => $request->user()->id, 'title' => $data['title'], 'description' => $data['description'] ?? null, 'subject' => $data['subject'] ?? null, 'audience' => $data['audience'] ?? [], 'status' => 'draft']);
            foreach ($data['lessons'] ?? [] as $i => $lesson) {
                CourseLesson::create(['id' => (string) Str::ulid(), 'course_id' => $course->id, 'title' => $lesson['title'], 'body' => $lesson['body'] ?? null, 'content_type' => $lesson['content_type'], 'resource_url' => $lesson['resource_url'] ?? null, 'position' => $i + 1, 'is_published' => $lesson['is_published'] ?? true]);
            }$revisions->capture($course, $request->user()->id, 'course.created');

            return $course->load('lessons');
        }, 3);
        $audit->record('course.created', $org->id, $course, ['lesson_count' => $course->lessons->count()]);

        return response()->json(['course' => $course], 201);
    }

    public function update(Request $request, string $courseId, AuditLogger $audit, CourseRevisionRecorder $revisions)
    {
        $org = $request->attributes->get('organization');
        $course = Course::where('organization_id', $org->id)->whereKey($courseId)->firstOrFail();
        $this->authorizeCourseManager($request, $course);
        $data = $request->validate([
            'title' => 'sometimes|required|string|max:200', 'description' => 'sometimes|nullable|string|max:10000', 'subject' => 'sometimes|nullable|string|max:120', 'audience' => 'sometimes|array|max:300', 'audience.*' => 'string|max:100',
            'lessons' => 'sometimes|array|max:200', 'lessons.*.id' => 'sometimes|ulid|distinct', 'lessons.*.title' => 'required_with:lessons|string|max:200', 'lessons.*.body' => 'nullable|string|max:30000', 'lessons.*.content_type' => 'required_with:lessons|in:text,video', 'lessons.*.resource_url' => 'nullable|required_if:lessons.*.content_type,video|url|starts_with:https://', 'lessons.*.is_published' => 'sometimes|boolean',
        ]);
        [$updated,$changedFields] = DB::transaction(function () use ($course, $data, $request, $revisions, $audit, $org) {
            $locked = Course::where('organization_id', $course->organization_id)->whereKey($course->id)->lockForUpdate()->firstOrFail();
            $changes = [];
            foreach (['title', 'description', 'subject', 'audience'] as $key) {
                if (array_key_exists($key, $data) && $locked->{$key} != $data[$key]) {
                    $changes[$key] = $data[$key];
                }
            }
            if ($changes) {
                $locked->update($changes);
            }$changedFields = array_keys($changes);
            if (array_key_exists('lessons', $data)) {
                $submitted = $data['lessons'];
                $existing = $locked->lessons()->orderBy('position')->get()->keyBy('id');
                $submittedIds = collect($submitted)->pluck('id')->filter()->values();
                $lessonChanged = false;
                abort_unless($submittedIds->count() === $existing->only($submittedIds->all())->count(), 422, 'شناسه‌ی یک یا چند درس به این دوره تعلق ندارد یا دیگر فعال نیست.');
                foreach ($existing as $lesson) {
                    if (! $submittedIds->contains($lesson->id)) {
                        $lesson->delete();
                        $lessonChanged = true;
                    }
                }
                foreach ($submitted as $index => $item) {
                    $id = $item['id'] ?? null;
                    $lesson = $id ? $existing->get($id) : null;
                    $attrs = ['title' => $item['title'], 'body' => $item['body'] ?? null, 'content_type' => $item['content_type'], 'resource_url' => $item['resource_url'] ?? null, 'position' => $index + 1, 'is_published' => array_key_exists('is_published', $item) ? (bool) $item['is_published'] : ($lesson ? (bool) $lesson->is_published : true)];
                    if ($lesson) {
                        $different = false;
                        foreach ($attrs as $key => $value) {
                            if ($lesson->{$key} != $value) {
                                $different = true;
                                break;
                            }
                        }if ($different) {
                            $lesson->update($attrs);
                            $lessonChanged = true;
                        }
                    } else {
                        CourseLesson::create(['id' => (string) Str::ulid(), 'course_id' => $locked->id] + $attrs);
                        $lessonChanged = true;
                    }
                }
                if ($lessonChanged) {
                    $changedFields[] = 'lessons';
                }
            }
            abort_if($locked->status === 'published' && ! $locked->lessons()->where('is_published', true)->exists(), 422, 'دوره‌ی منتشرشده باید دست‌کم یک درس منتشرشده داشته باشد.');
            if ($changedFields) {
                $revisions->capture($locked, $request->user()->id, 'course.updated');
                $audit->record('course.updated', $org->id, $locked, ['changed_fields' => array_values(array_unique($changedFields))]);
            }

            return [$locked->fresh(), array_values(array_unique($changedFields))];
        }, 3);

        return response()->json(['course' => $updated]);
    }

    public function uploadLessonAttachment(Request $request, string $courseId, string $lessonId, AuditLogger $audit, CourseRevisionRecorder $revisions)
    {
        $org = $request->attributes->get('organization');
        $course = Course::where('organization_id', $org->id)->whereKey($courseId)->firstOrFail();
        $this->authorizeCourseManager($request, $course);
        $lesson = CourseLesson::where('course_id', $course->id)->whereKey($lessonId)->firstOrFail();
        $file = $request->validate(['file' => 'required|file|max:10240|mimes:pdf,jpg,jpeg,png,doc,docx,xls,xlsx,mp3,mp4,webm'])['file'];
        abort_if(Attachment::where('organization_id', $org->id)->where('course_lesson_id', $lesson->id)->count() >= 10, 422, 'برای هر درس حداکثر ۱۰ فایل مجاز است.');
        $id = (string) Str::ulid();
        $path = $file->storeAs('course-content/'.$org->id.'/'.$course->id.'/'.$lesson->id, $id.'.'.($file->guessExtension() ?: 'bin'), 'private');
        abort_unless(is_string($path) && $path !== '', 503, 'ذخیره‌سازی فایل در دسترس نیست.');
        try {
            $attachment = DB::transaction(function () use ($course, $lesson, $file, $id, $path, $request, $revisions, $org) {
                $locked = Course::where('organization_id', $course->organization_id)->whereKey($course->id)->lockForUpdate()->firstOrFail();
                $lockedLesson = CourseLesson::where('course_id', $locked->id)->whereKey($lesson->id)->firstOrFail();
                abort_if(Attachment::where('organization_id', $org->id)->where('course_lesson_id', $lockedLesson->id)->count() >= 10, 422, 'برای هر درس حداکثر ۱۰ فایل مجاز است.');
                $item = Attachment::create(['id' => $id, 'organization_id' => $org->id, 'uploader_id' => $request->user()->id, 'course_lesson_id' => $lockedLesson->id, 'disk_path' => $path, 'original_name' => basename($file->getClientOriginalName()), 'mime_type' => $file->getMimeType() ?: 'application/octet-stream', 'size_bytes' => $file->getSize()]);
                $revisions->capture($locked, $request->user()->id, 'lesson.attachment_added');

                return $item;
            }, 3);
        } catch (\Throwable $e) {
            Storage::disk('private')->delete($path);
            throw $e;
        }
        $audit->record('course.lesson_attachment_uploaded', $org->id, $attachment, ['course_id' => $course->id, 'lesson_id' => $lesson->id, 'size_bytes' => $attachment->size_bytes]);

        return response()->json(['id' => $attachment->id, 'name' => $attachment->original_name, 'mime' => $attachment->mime_type, 'size' => $attachment->size_bytes], 201);
    }

    public function deleteLessonAttachment(Request $request, string $courseId, string $lessonId, string $attachmentId, AuditLogger $audit, CourseRevisionRecorder $revisions)
    {
        $org = $request->attributes->get('organization');
        $course = Course::where('organization_id', $org->id)->whereKey($courseId)->firstOrFail();
        $this->authorizeCourseManager($request, $course);
        $attachment = DB::transaction(function () use ($course, $lessonId, $attachmentId, $request, $revisions, $org) {
            $locked = Course::where('organization_id', $course->organization_id)->whereKey($course->id)->lockForUpdate()->firstOrFail();
            $lesson = CourseLesson::where('course_id', $locked->id)->whereKey($lessonId)->firstOrFail();
            $item = Attachment::where('organization_id', $org->id)->where('course_lesson_id', $lesson->id)->whereKey($attachmentId)->firstOrFail();
            $item->delete();
            $revisions->capture($locked, $request->user()->id, 'lesson.attachment_removed');

            return $item;
        }, 3);
        $audit->record('course.lesson_attachment_deleted', $org->id, $attachment, ['course_id' => $course->id, 'lesson_id' => $lessonId, 'file_retained_for_history' => true]);

        return response()->json(['status' => 'deleted', 'retained_for_history' => true]);
    }

    public function addLesson(Request $request, string $courseId, AuditLogger $audit, CourseRevisionRecorder $revisions)
    {
        $org = $request->attributes->get('organization');
        $course = Course::where('organization_id', $org->id)->whereKey($courseId)->firstOrFail();
        $this->authorizeCourseManager($request, $course);
        $data = $request->validate(['title' => 'required|string|max:200', 'body' => 'nullable|string|max:30000', 'content_type' => 'required|in:text,video', 'resource_url' => 'nullable|required_if:content_type,video|url|starts_with:https://', 'is_published' => 'sometimes|boolean', 'position' => 'nullable|integer|min:1']);
        $lesson = DB::transaction(function () use ($course, $data, $request, $revisions) {
            $locked = Course::where('organization_id', $course->organization_id)->whereKey($course->id)->lockForUpdate()->firstOrFail();
            $lesson = CourseLesson::create(['id' => (string) Str::ulid(), 'course_id' => $locked->id, 'title' => $data['title'], 'body' => $data['body'] ?? null, 'content_type' => $data['content_type'], 'resource_url' => $data['resource_url'] ?? null, 'is_published' => $data['is_published'] ?? true, 'position' => $data['position'] ?? (($locked->lessons()->max('position') ?? 0) + 1)]);
            $revisions->capture($locked, $request->user()->id, 'lesson.created');

            return $lesson;
        }, 3);
        $audit->record('course.lesson_created', $org->id, $lesson, ['course_id' => $course->id]);

        return response()->json(['lesson' => $lesson], 201);
    }

    public function updateLesson(Request $request, string $courseId, string $lessonId, AuditLogger $audit, CourseRevisionRecorder $revisions)
    {
        $org = $request->attributes->get('organization');
        $course = Course::where('organization_id', $org->id)->whereKey($courseId)->firstOrFail();
        $this->authorizeCourseManager($request, $course);
        $data = $request->validate(['title' => 'sometimes|required|string|max:200', 'body' => 'sometimes|nullable|string|max:30000', 'content_type' => 'sometimes|in:text,video', 'resource_url' => 'sometimes|nullable|required_if:content_type,video|url|starts_with:https://', 'is_published' => 'sometimes|boolean', 'position' => 'sometimes|integer|min:1']);
        [$lesson,$changedFields] = DB::transaction(function () use ($course, $lessonId, $data, $request, $revisions) {
            $locked = Course::where('organization_id', $course->organization_id)->whereKey($course->id)->lockForUpdate()->firstOrFail();
            $lesson = CourseLesson::where('course_id', $locked->id)->whereKey($lessonId)->firstOrFail();
            $changes = [];
            foreach ($data as $key => $value) {
                if ($lesson->{$key} != $value) {
                    $changes[$key] = $value;
                }
            }if ($changes) {
                $lesson->update($changes);
                $revisions->capture($locked, $request->user()->id, 'lesson.updated');
            }

            return [$lesson->fresh(), array_keys($changes)];
        }, 3);
        if ($changedFields) {
            $audit->record('course.lesson_updated', $org->id, $lesson, ['course_id' => $course->id, 'changed_fields' => $changedFields]);
        }

        return response()->json(['lesson' => $lesson]);
    }

    public function deleteLesson(Request $request, string $courseId, string $lessonId, AuditLogger $audit, CourseRevisionRecorder $revisions)
    {
        $org = $request->attributes->get('organization');
        $course = Course::where('organization_id', $org->id)->whereKey($courseId)->firstOrFail();
        $this->authorizeCourseManager($request, $course);
        $lesson = DB::transaction(function () use ($course, $lessonId, $request, $revisions) {
            $locked = Course::where('organization_id', $course->organization_id)->whereKey($course->id)->lockForUpdate()->firstOrFail();
            $lesson = CourseLesson::where('course_id', $locked->id)->whereKey($lessonId)->firstOrFail();
            if ($locked->status === 'published' && $locked->lessons()->where('is_published', true)->count() <= 1) {
                abort(409, 'دوره‌ی منتشرشده باید دست‌کم یک درس منتشرشده داشته باشد.');
            }$lesson->delete();
            $revisions->capture($locked, $request->user()->id, 'lesson.deleted');

            return $lesson;
        }, 3);
        $audit->record('course.lesson_deleted', $org->id, $lesson, ['course_id' => $course->id]);

        return response()->json(['status' => 'deleted']);
    }

    public function delete(Request $request, string $courseId, AuditLogger $audit, CourseRevisionRecorder $revisions)
    {
        $org = $request->attributes->get('organization');
        $course = Course::where('organization_id', $org->id)->whereKey($courseId)->firstOrFail();
        $this->authorizeCourseManager($request, $course);
        DB::transaction(function () use ($course, $request, $revisions) {
            $locked = Course::where('organization_id', $course->organization_id)->whereKey($course->id)->lockForUpdate()->firstOrFail();
            abort_unless($locked->status === 'draft' && ! $locked->enrollments()->where('status', 'active')->whereHas('student', fn ($q) => $q->where('organization_id', $locked->organization_id))->exists(), 409, 'فقط دوره‌ی پیش‌نویس بدون ثبت‌نام فعال قابل حذف است.');
            $revisions->capture($locked, $request->user()->id, 'course.deleted');
            $locked->delete();
        }, 3);
        $audit->record('course.deleted', $org->id, $course);

        return response()->json(['status' => 'deleted']);
    }

    public function publish(Request $request, string $courseId, AuditLogger $audit, CourseRevisionRecorder $revisions)
    {
        $org = $request->attributes->get('organization');
        $course = Course::where('organization_id', $org->id)->whereKey($courseId)->firstOrFail();
        $this->authorizeCourseManager($request, $course);
        $course = DB::transaction(function () use ($course, $request, $revisions) {
            $locked = Course::where('organization_id', $course->organization_id)->whereKey($course->id)->lockForUpdate()->firstOrFail();
            abort_if(! $locked->lessons()->where('is_published', true)->exists(), 422, 'برای انتشار، دست‌کم یک محتوای منتشرشده لازم است.');
            $locked->update(['status' => 'published', 'published_at' => now()]);
            $revisions->capture($locked, $request->user()->id, 'course.published');

            return $locked->fresh();
        }, 3);
        $audit->record('course.published', $org->id, $course);

        return response()->json(['course' => $course]);
    }

    public function enroll(Request $request, string $courseId, AuditLogger $audit)
    {
        $org = $request->attributes->get('organization');
        $course = Course::where('organization_id', $org->id)->whereKey($courseId)->firstOrFail();
        $this->authorizeCourseManager($request, $course);
        $data = $request->validate(['student_ids' => 'required|array|min:1|max:100', 'student_ids.*' => 'required|ulid|distinct']);
        $students = Student::where('organization_id', $org->id)->where('registration_status', 'active')->whereIn('id', $data['student_ids'])->get();
        abort_unless($students->count() === count($data['student_ids']), 422, 'یک یا چند دانش‌آموز فعال در این سازمان یافت نشد.');
        DB::transaction(function () use ($students, $course, $request) {
            foreach ($students as $student) {
                $enrollment = CourseEnrollment::firstOrNew(['course_id' => $course->id, 'student_id' => $student->id]);
                if (! $enrollment->exists) {
                    $enrollment->id = (string) Str::ulid();
                }$enrollment->fill(['status' => 'active', 'enrolled_by' => $request->user()->id, 'enrolled_at' => now()])->save();
            }
        }, 3);
        $audit->record('course.students_enrolled', $org->id, $course, ['student_count' => $students->count()]);

        return response()->json(['enrolled_count' => $students->count()]);
    }

    public function revisions(Request $request, string $courseId)
    {
        $org = $request->attributes->get('organization');
        $course = Course::where('organization_id', $org->id)->whereKey($courseId)->firstOrFail();
        $this->authorizeCourseManager($request, $course);
        $revisions = CourseRevision::where('course_id', $course->id)->with('changedBy:id,name')->orderByDesc('revision_number')->paginate(30);

        return response()->json($revisions);
    }

    public function restoreRevision(Request $request, string $courseId, string $revisionId, AuditLogger $audit, CourseRevisionRecorder $revisions)
    {
        $org = $request->attributes->get('organization');
        $course = Course::where('organization_id', $org->id)->whereKey($courseId)->firstOrFail();
        $this->authorizeCourseManager($request, $course);
        $source = CourseRevision::where('course_id', $course->id)->whereKey($revisionId)->firstOrFail();
        $snapshot = $source->snapshot;
        abort_unless(is_array($snapshot) && isset($snapshot['course']) && is_array($snapshot['course']) && isset($snapshot['lessons']) && is_array($snapshot['lessons']) && count($snapshot['lessons']) <= 200, 422, 'نسخه‌ی ذخیره‌شده معتبر نیست.');
        foreach ($snapshot['lessons'] as $lessonData) {
            abort_unless(is_array($lessonData) && isset($lessonData['id'],$lessonData['title']) && in_array($lessonData['content_type'] ?? 'text', ['text', 'video'], true), 422, 'محتوای نسخه‌ی ذخیره‌شده معتبر نیست.');
            abort_unless(is_array($lessonData['attachments'] ?? []), 422, 'فهرست فایل‌های نسخه معتبر نیست.');
            foreach ($lessonData['attachments'] ?? [] as $attachmentId) {
                abort_unless(is_string($attachmentId) && strlen($attachmentId) === 26 && ctype_alnum($attachmentId), 422, 'شناسه‌ی پیوست نسخه معتبر نیست.');
            }
        }
        $restored = DB::transaction(function () use ($course, $snapshot, $request, $revisions) {
            $locked = Course::where('organization_id', $course->organization_id)->whereKey($course->id)->lockForUpdate()->firstOrFail();
            $fields = $snapshot['course'];
            $locked->update(['title' => $fields['title'] ?? $locked->title, 'description' => $fields['description'] ?? null, 'subject' => $fields['subject'] ?? null, 'audience' => $fields['audience'] ?? [], 'status' => in_array($fields['status'] ?? 'draft', ['draft', 'published'], true) ? $fields['status'] : 'draft', 'published_at' => $fields['published_at'] ?? null]);
            $targetIds = collect($snapshot['lessons'])->pluck('id')->values();
            $active = $locked->lessons()->get();
            foreach ($active as $existing) {
                if (! $targetIds->contains($existing->id)) {
                    $existing->delete();
                }
            }
            foreach ($snapshot['lessons'] as $lessonData) {
                $attrs = ['title' => $lessonData['title'], 'body' => $lessonData['body'] ?? null, 'content_type' => $lessonData['content_type'] ?? 'text', 'resource_url' => $lessonData['resource_url'] ?? null, 'position' => (int) ($lessonData['position'] ?? 1), 'is_published' => (bool) ($lessonData['is_published'] ?? true)];
                $lesson = CourseLesson::withTrashed()->where('course_id', $locked->id)->whereKey($lessonData['id'])->first();
                if ($lesson) {
                    if ($lesson->trashed()) {
                        $lesson->restore();
                    }$lesson->update($attrs);
                } else {
                    CourseLesson::create(['id' => $lessonData['id'], 'course_id' => $locked->id] + $attrs);
                }
            }
            $allLessonIds = CourseLesson::withTrashed()->where('course_id', $locked->id)->pluck('id');
            $expectedFiles = [];
            foreach ($snapshot['lessons'] as $lessonData) {
                foreach ($lessonData['attachments'] ?? [] as $attachmentId) {
                    $expectedFiles[$attachmentId] = $lessonData['id'];
                }
            }$storedFiles = $expectedFiles ? Attachment::withTrashed()->where('organization_id', $locked->organization_id)->whereIn('id', array_keys($expectedFiles))->whereIn('course_lesson_id', $allLessonIds)->get()->keyBy('id') : collect();
            abort_unless($storedFiles->count() === count($expectedFiles), 422, 'یک یا چند فایل نسخه در storage metadata موجود نیست.');
            foreach ($expectedFiles as $attachmentId => $expectedLessonId) {
                abort_unless($storedFiles->get($attachmentId)?->course_lesson_id === $expectedLessonId, 422, 'پیوست نسخه به درس دیگری متصل شده است.');
            }$allFiles = Attachment::withTrashed()->where('organization_id', $locked->organization_id)->whereIn('course_lesson_id', $allLessonIds)->get();
            foreach ($allFiles as $file) {
                if (isset($expectedFiles[$file->id])) {
                    if ($file->trashed()) {
                        $file->restore();
                    }
                } elseif (! $file->trashed()) {
                    $file->delete();
                }
            }
            abort_if($locked->status === 'published' && ! $locked->lessons()->where('is_published', true)->exists(), 422, 'نسخه‌ی منتشرشده باید دست‌کم یک درس منتشرشده داشته باشد.');
            $revisions->capture($locked, $request->user()->id, 'course.restored');

            return $locked->fresh();
        }, 3);
        $audit->record('course.revision_restored', $org->id, $restored, ['source_revision_id' => $source->id, 'source_revision_number' => $source->revision_number]);

        return response()->json(['course' => $restored, 'restored_revision_id' => $source->id]);
    }

    public function analytics(Request $request, string $courseId)
    {
        $org = $request->attributes->get('organization');
        $course = Course::where('organization_id', $org->id)->whereKey($courseId)->firstOrFail();
        $this->authorizeCourseManager($request, $course);
        $lessons = $course->lessons()->where('is_published', true)->get(['id', 'title', 'position']);
        $enrollments = CourseEnrollment::where('course_id', $course->id)->where('status', 'active')->whereHas('student', fn ($q) => $q->where('organization_id', $org->id))->with('student:id,first_name,last_name,student_number,grade')->get();
        $studentIds = $enrollments->pluck('student_id');
        $assignments = CourseAssignment::where('course_id', $course->id)->where('status', 'published')->orderBy('due_at')->get(['id', 'title', 'points', 'due_at']);
        $assignmentIds = $assignments->pluck('id');
        $submissions = $studentIds->isEmpty() || $assignmentIds->isEmpty() ? collect() : AssignmentSubmission::whereIn('student_id', $studentIds)->whereHas('student', fn ($student) => $student->where('organization_id', $org->id))->whereIn('assignment_id', $assignmentIds)->whereHas('assignment', fn ($assignment) => $assignment->where('course_id', $course->id))->get()->groupBy('student_id');
        $possibleGradePoints = (float) $assignments->sum('points');
        $lessonIds = $lessons->pluck('id');
        $progress = $studentIds->isEmpty() || $lessonIds->isEmpty() ? collect() : LessonProgress::whereIn('student_id', $studentIds)->whereHas('student', fn ($student) => $student->where('organization_id', $org->id))->whereIn('lesson_id', $lessonIds)->whereHas('lesson', fn ($lesson) => $lesson->where('course_id', $course->id))->get()->groupBy('student_id');
        $rows = $enrollments->map(function ($enrollment) use ($progress, $lessons, $submissions, $assignments, $possibleGradePoints) {
            $student = $enrollment->student;
            $records = $progress->get($enrollment->student_id, collect());
            $completed = $records->whereNotNull('completed_at')->unique('lesson_id')->count();
            $graded = $submissions->get($enrollment->student_id, collect());
            $earned = (float) $graded->whereNotNull('score')->sum('score');
            $gradedCount = $graded->whereNotNull('score')->count();
            $possibleForGrade = $possibleGradePoints;

            return ['student' => ['id' => $student?->id, 'first_name' => $student?->first_name, 'last_name' => $student?->last_name, 'student_number' => $student?->student_number, 'grade' => $student?->grade], 'completed_lessons' => $completed, 'total_lessons' => $lessons->count(), 'completion_percent' => $lessons->isEmpty() ? 0 : round($completed / $lessons->count() * 100, 1), 'graded_assignments' => $gradedCount, 'published_assignments' => count($assignments), 'ungraded_submissions' => $graded->whereNull('score')->whereNotNull('submitted_at')->count(), 'earned_points' => round($earned, 2), 'possible_points' => round($possibleForGrade, 2), 'course_grade_percent' => $possibleForGrade > 0 ? round(min(100, $earned / $possibleForGrade * 100), 1) : null, 'last_activity' => $records->max('updated_at')];
        });
        $total = $rows->sum('completed_lessons');
        $possible = $rows->count() * $lessons->count();
        $gradeRows = $rows->whereNotNull('course_grade_percent');

        return response()->json(['course' => ['id' => $course->id, 'title' => $course->title, 'status' => $course->status], 'summary' => ['active_enrollments' => $rows->count(), 'published_lessons' => $lessons->count(), 'completed_lesson_records' => $total, 'average_completion_percent' => $possible ? round($total / $possible * 100, 1) : 0, 'published_assignments' => count($assignments), 'possible_grade_points' => round($possibleGradePoints, 2), 'average_course_grade_percent' => $gradeRows->isNotEmpty() ? round($gradeRows->avg('course_grade_percent'), 1) : null], 'lessons' => $lessons->map(fn ($l) => ['id' => $l->id, 'title' => $l->title, 'position' => $l->position]), 'assignments' => $assignments->map(fn ($a) => ['id' => $a->id, 'title' => $a->title, 'points' => $a->points, 'due_at' => $a->due_at]), 'students' => $rows]);
    }

    public function progress(Request $request, string $courseId, string $lessonId, AuditLogger $audit)
    {
        $org = $request->attributes->get('organization');
        $course = Course::where('organization_id', $org->id)->whereKey($courseId)->where('status', 'published')->firstOrFail();
        $lesson = CourseLesson::where('course_id', $course->id)->whereKey($lessonId)->where('is_published', true)->firstOrFail();
        $data = $request->validate(['completed' => 'required|boolean', 'student_id' => 'sometimes|nullable|ulid']);
        $students = $this->accessibleStudents($request);
        $student = isset($data['student_id']) ? $students->firstWhere('id', $data['student_id']) : null;
        if (array_key_exists('student_id', $data)) {
            abort_unless($student, 403, 'دانش‌آموز انتخاب‌شده به این حساب تعلق ندارد.');
        }
        if (! $student) {
            $ownStudent = $students->firstWhere('user_id', $request->user()->id);
            if ($ownStudent) {
                $student = $ownStudent;
            } elseif ($students->count() === 1) {
                $student = $students->first();
            } else {
                abort(422, 'برای ثبت پیشرفت، دانش‌آموز موردنظر را مشخص کنید.');
            }
        }
        abort_unless($this->canAccessCourse($course, collect([$student])), 403, 'این دوره برای حساب دانش‌آموز فعال نیست.');
        $progress = DB::transaction(function () use ($courseId, $lessonId, $student, $request, $data, $audit, $org) {
            $lockedCourse = Course::where('organization_id', $org->id)->whereKey($courseId)->where('status', 'published')->lockForUpdate()->firstOrFail();
            $lockedLesson = CourseLesson::where('course_id', $lockedCourse->id)->whereKey($lessonId)->where('is_published', true)->lockForUpdate()->firstOrFail();
            $lockedStudent = app(StudentAccessScope::class)->lockForActiveRole($org->id, $request->user(), $request->attributes->get('membership'), $student->id);
            abort_unless($lockedStudent && $this->canAccessCourse($lockedCourse, collect([$lockedStudent])), 403, 'دسترسی دانش‌آموز به دوره تغییر کرده است.');
            $now = now();
            LessonProgress::upsert([[
                'id' => (string) Str::ulid(),
                'lesson_id' => $lockedLesson->id,
                'student_id' => $lockedStudent->id,
                'updated_by' => $request->user()->id,
                'completed_at' => $data['completed'] ? $now : null,
                'created_at' => $now,
                'updated_at' => $now,
            ]], ['lesson_id', 'student_id'], ['updated_by', 'completed_at', 'updated_at']);
            $progress = LessonProgress::where('lesson_id', $lockedLesson->id)->where('student_id', $lockedStudent->id)->firstOrFail();
            $audit->record('course.lesson_progress_updated', $org->id, $progress, ['student_id' => $lockedStudent->id, 'completed' => $data['completed']]);

            return $progress;
        }, 3);

        return response()->json(['lesson_id' => $lesson->id, 'completed_at' => $progress->completed_at]);
    }

    private function accessibleStudents(Request $request)
    {
        $org = $request->attributes->get('organization');

        return app(StudentAccessScope::class)->forActiveRole($org->id, $request->user(), $request->attributes->get('membership'))->get();
    }

    private function canAccessCourse(Course $course, $students): bool
    {
        if ($course->status !== 'published') {
            return false;
        }$audience = $course->audience ?? [];
        foreach ($students as $student) {
            if (empty($audience) || in_array($student->id, $audience, true) || in_array($student->grade, $audience, true) || $course->enrollments()->where('student_id', $student->id)->where('status', 'active')->exists()) {
                return true;
            }
        }

        return false;
    }

    private function isPrivilegedManager(Request $request): bool
    {
        $membership = $request->attributes->get('membership');

        return $request->user()->is_platform_admin || in_array($membership?->role_key, ['organization_admin', 'school_manager'], true) || ($membership?->hasPermission('courses.manage') ?? false);
    }

    private function canManage(Request $request): bool
    {
        $membership = $request->attributes->get('membership');

        return $this->isPrivilegedManager($request) || $membership?->role_key === 'teacher';
    }

    private function canManageCourse(Request $request, Course $course): bool
    {
        $membership = $request->attributes->get('membership');

        return $this->isPrivilegedManager($request) || ($membership?->role_key === 'teacher' && $course->created_by === $request->user()->id);
    }

    private function authorizeManager(Request $request): void
    {
        abort_unless($this->canManage($request), 403, 'دسترسی مدیریت محتوا لازم است.');
    }

    private function authorizeCourseManager(Request $request, Course $course): void
    {
        abort_unless($this->canManageCourse($request, $course), 403, 'فقط ایجادکننده‌ی دوره یا مدیر مجاز می‌تواند آن را مدیریت کند.');
    }
}
