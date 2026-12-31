<?php

namespace App\Services;

use App\Models\Course;
use App\Models\CourseRevision;
use Illuminate\Support\Str;

class CourseRevisionRecorder
{
    public function capture(Course $course, ?string $actorId, string $changeType): CourseRevision
    {
        $locked = Course::where('organization_id', $course->organization_id)->whereKey($course->id)->lockForUpdate()->with(['lessons.attachments' => fn ($query) => $query->where('organization_id', $course->organization_id)])->firstOrFail();
        $revision = (int) (CourseRevision::where('course_id', $locked->id)->max('revision_number') ?? 0) + 1;
        $snapshot = ['course' => ['title' => $locked->title, 'description' => $locked->description, 'subject' => $locked->subject, 'audience' => $locked->audience, 'status' => $locked->status, 'published_at' => $locked->published_at?->toIso8601String()], 'lessons' => $locked->lessons->map(fn ($lesson) => ['id' => $lesson->id, 'title' => $lesson->title, 'body' => $lesson->body, 'content_type' => $lesson->content_type, 'resource_url' => $lesson->resource_url, 'position' => $lesson->position, 'is_published' => $lesson->is_published, 'attachments' => $lesson->attachments->pluck('id')->values()->all()])->values()->all()];

        return CourseRevision::create(['id' => (string) Str::ulid(), 'course_id' => $locked->id, 'revision_number' => $revision, 'changed_by' => $actorId, 'change_type' => $changeType, 'snapshot' => $snapshot, 'created_at' => now()]);
    }
}
