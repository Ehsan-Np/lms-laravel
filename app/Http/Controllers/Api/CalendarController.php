<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Announcement;
use App\Models\CourseAssignment;
use App\Models\CourseEnrollment;
use App\Models\Exam;
use App\Models\Reminder;
use App\Services\StudentAccessScope;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;

class CalendarController extends Controller
{
    public function index(Request $request)
    {
        $org = $request->attributes->get('organization');
        $membership = $request->attributes->get('membership');
        $user = $request->user();
        $filters = Validator::make($request->query(), ['from' => 'sometimes|nullable|date', 'to' => 'sometimes|nullable|date'])->validate();
        $from = isset($filters['from']) ? CarbonImmutable::parse($filters['from'])->startOfDay() : CarbonImmutable::today();
        $to = isset($filters['to']) ? CarbonImmutable::parse($filters['to'])->endOfDay() : $from->addDays(30)->endOfDay();
        abort_if($to->lessThan($from), 422, 'پایان بازه نمی‌تواند پیش از شروع باشد.');
        abort_if($to->greaterThan($from->addDays(89)->endOfDay()), 422, 'بازه‌ی تقویم حداکثر ۹۰ روز است.');
        $role = $membership?->role_key;
        $admin = $user->is_platform_admin || in_array($role, ['organization_admin', 'school_manager'], true);
        $courseManager = $admin || ($membership?->hasPermission('courses.manage') ?? false);
        $examManager = $admin || in_array($role, ['teacher'], true) || ($membership?->hasPermission('exams.manage') ?? false);
        $reminderManager = $admin || in_array($role, ['teacher'], true) || ($membership?->hasPermission('reminders.manage') ?? false);
        $commsManager = $admin || ($membership?->hasPermission('comms.manage') ?? false);
        $students = app(StudentAccessScope::class)->forActiveRole($org->id, $user, $membership)->get(['id', 'family_id', 'user_id', 'grade', 'first_name', 'last_name']);
        $events = collect();
        $exams = Exam::where('organization_id', $org->id)->where('published', true)->whereNotNull('opens_at')->whereBetween('opens_at', [$from, $to])->latest('opens_at')->limit(500)->get();
        foreach ($exams as $exam) {
            if (! $examManager && ($students->isEmpty() || ! $this->audienceMatches($exam->audience ?? [], $students))) {
                continue;
            }$events->push(['id' => 'exam:'.$exam->id, 'type' => 'exam', 'title' => $exam->title, 'starts_at' => $exam->opens_at?->toIso8601String(), 'ends_at' => $exam->closes_at?->toIso8601String(), 'status' => $exam->status, 'url' => '/exams', 'details' => $exam->instructions]);
        }
        $assignments = CourseAssignment::where('status', 'published')->whereNotNull('due_at')->whereBetween('due_at', [$from, $to])->whereHas('course', fn ($q) => $q->where('organization_id', $org->id)->where('status', 'published'))->with('course:id,organization_id,created_by,title,audience')->orderBy('due_at')->limit(500)->get();
        foreach ($assignments as $assignment) {
            $course = $assignment->course;
            if (! $course) {
                continue;
            }$canManageThisCourse = $courseManager || ($role === 'teacher' && $course->created_by === $user->id);
            if (! $canManageThisCourse && ($students->isEmpty() || ! $this->courseMatches($course, $students))) {
                continue;
            }$events->push(['id' => 'assignment:'.$assignment->id, 'type' => 'assignment', 'title' => $assignment->title, 'starts_at' => $assignment->due_at?->toIso8601String(), 'ends_at' => $assignment->due_at?->toIso8601String(), 'status' => $assignment->status, 'url' => '/courses/'.$course->id, 'details' => $course->title]);
        }
        $reminders = Reminder::where('organization_id', $org->id)->where('status', 'scheduled')->whereBetween('remind_at', [$from, $to])->when(! $reminderManager, fn ($q) => $q->where('created_by', $user->id))->orderBy('remind_at')->limit(500)->get();
        foreach ($reminders as $reminder) {
            $events->push(['id' => 'reminder:'.$reminder->id, 'type' => 'reminder', 'title' => $reminder->title, 'starts_at' => $reminder->remind_at?->toIso8601String(), 'ends_at' => $reminder->remind_at?->toIso8601String(), 'status' => $reminder->status, 'url' => '/notes', 'details' => $reminder->body]);
        }
        if ($commsManager || ($membership?->hasPermission('comms.publish') ?? false)) {
            $announcements = Announcement::where('organization_id', $org->id)->where('status', 'scheduled')->whereBetween('scheduled_at', [$from, $to])->when(! $commsManager, fn ($q) => $q->where('author_id', $user->id))->orderBy('scheduled_at')->limit(300)->get();
            foreach ($announcements as $announcement) {
                $events->push(['id' => 'announcement:'.$announcement->id, 'type' => 'announcement', 'title' => $announcement->title, 'starts_at' => $announcement->scheduled_at?->toIso8601String(), 'ends_at' => $announcement->scheduled_at?->toIso8601String(), 'status' => $announcement->status, 'url' => '/announcements', 'details' => null]);
            }
        }

        return response()->json(['from' => $from->toDateString(), 'to' => $to->toDateString(), 'data' => $events->sortBy('starts_at')->values()]);
    }

    private function audienceMatches(array $audience, $students): bool
    {
        if (! $audience) {
            return true;
        }foreach ($students as $student) {
            if (in_array($student->id, $audience, true) || in_array($student->grade, $audience, true)) {
                return true;
            }
        }

        return false;
    }

    private function courseMatches($course, $students): bool
    {
        $audience = $course->audience ?? [];
        foreach ($students as $student) {
            if (empty($audience) || in_array($student->id, $audience, true) || in_array($student->grade, $audience, true) || CourseEnrollment::where('course_id', $course->id)->where('student_id', $student->id)->where('status', 'active')->exists()) {
                return true;
            }
        }

        return false;
    }
}
