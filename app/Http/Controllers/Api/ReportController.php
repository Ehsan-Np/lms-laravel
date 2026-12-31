<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Classroom;
use App\Models\Conversation;
use App\Models\Course;
use App\Models\CourseEnrollment;
use App\Models\Exam;
use App\Models\ExamAttempt;
use App\Models\Family;
use App\Models\FamilyGuardian;
use App\Models\Invoice;
use App\Models\LessonProgress;
use App\Models\MessageReport;
use App\Models\Student;
use App\Models\StudentEnrollment;
use App\Services\AuditLogger;
use App\Services\PersianSpreadsheetExportService;
use App\Services\StudentAccessScope;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;

class ReportController extends Controller
{
    private const LABELS = [
        'students' => 'دانش‌آموزان', 'registrations' => 'ثبت‌نام‌ها', 'learning' => 'یادگیری و پیشرفت',
        'exams' => 'آزمون‌ها', 'finance' => 'مالی', 'communications' => 'ارتباطات',
    ];

    public function catalog(Request $request)
    {
        $types = [];
        foreach (array_keys(self::LABELS) as $type) {
            if ($this->canViewType($request, $type)) {
                $types[] = ['id' => $type, 'label' => self::LABELS[$type]];
            }
        }

        return response()->json(['reports' => $types])->header('Cache-Control', 'no-store, private');
    }

    public function options(Request $request)
    {
        $filters = $request->validate(['resource' => 'required|in:students,finance_students,courses,exams', 'q' => 'sometimes|nullable|string|max:120', 'page' => 'sometimes|integer|min:1']);
        $resource = $filters['resource'];
        $permissionType = match ($resource) {
            'students' => 'students','finance_students' => 'finance','courses' => 'learning','exams' => 'exams'
        };
        abort_unless($this->canViewType($request, $permissionType), 403, 'برای این فهرست گزینه دسترسی ندارید.');
        $search = trim($filters['q'] ?? '');
        if (in_array($resource, ['students', 'finance_students'], true)) {
            $query = $resource === 'finance_students' ? $this->financeStudentIds($request) : $this->visibleStudents($request);
            $query->where('registration_status', 'active')->when($search !== '', fn ($q) => $q->where(fn ($s) => $s->where('first_name', 'like', '%'.$search.'%')->orWhere('last_name', 'like', '%'.$search.'%')->orWhere('student_number', 'like', '%'.$search.'%')))->orderBy('last_name')->orderBy('first_name');
            $page = $query->paginate(50, ['id', 'first_name', 'last_name', 'student_number', 'grade']);
            $page->getCollection()->transform(fn ($s) => ['id' => $s->id, 'label' => trim($s->first_name.' '.$s->last_name), 'detail' => $s->student_number ?: $s->grade]);
        } elseif ($resource === 'courses') {
            $query = $this->visibleCourses($request)->when($search !== '', fn ($q) => $q->where(fn ($s) => $s->where('title', 'like', '%'.$search.'%')->orWhere('subject', 'like', '%'.$search.'%')))->orderBy('title');
            $page = $query->paginate(50, ['id', 'title', 'subject']);
            $page->getCollection()->transform(fn ($c) => ['id' => $c->id, 'label' => $c->title, 'detail' => $c->subject]);
        } else {
            $query = $this->visibleExams($request)->when($search !== '', fn ($q) => $q->where('title', 'like', '%'.$search.'%'))->orderByDesc('created_at');
            $page = $query->paginate(50, ['id', 'title', 'created_at']);
            $page->getCollection()->transform(fn ($e) => ['id' => $e->id, 'label' => $e->title, 'detail' => $e->published ? 'منتشرشده' : 'پیش‌نویس']);
        }

        return response()->json($page)->header('Cache-Control', 'no-store, private');
    }

    public function show(Request $request, string $type)
    {
        abort_unless(array_key_exists($type, self::LABELS), 404);
        abort_unless($this->canViewType($request, $type), 403, 'برای این گزارش مجوز کافی ندارید.');
        $filters = $this->filters($request, $type);
        $result = match ($type) {
            'students' => $this->students($request, $filters),
            'registrations' => $this->registrations($request, $filters),
            'learning' => $this->learning($request, $filters),
            'exams' => $this->exams($request, $filters),
            'finance' => $this->finance($request, $filters),
            'communications' => $this->communications($request, $filters),
        };

        return response()->json(['report' => ['id' => $type, 'title' => self::LABELS[$type]], 'filters' => $filters] + $result)->header('Cache-Control', 'no-store, private');
    }

    public function exportXlsx(Request $request, string $type, PersianSpreadsheetExportService $xlsx, AuditLogger $audit)
    {
        abort_unless(array_key_exists($type, self::LABELS), 404);
        abort_unless($this->canViewType($request, $type), 403, 'برای خروجی این گزارش مجوز کافی ندارید.');
        $filters = $this->filters($request, $type);
        $result = match ($type) {
            'students' => $this->students($request, $filters), 'registrations' => $this->registrations($request, $filters),
            'learning' => $this->learning($request, $filters), 'exams' => $this->exams($request, $filters),
            'finance' => $this->finance($request, $filters), 'communications' => $this->communications($request, $filters),
        };
        abort_if(count($result['rows']) > 5000 || ($result['summary']['truncated'] ?? false), 422, 'خروجی بیش از ۵۰۰۰ ردیف است؛ بازه یا فیلترها را محدود کنید.');
        $audit->record('report.exported_xlsx', $request->attributes->get('organization')->id, null, [
            'report_type' => $type, 'row_count' => count($result['rows']),
            'from' => $filters['from'] ?? null, 'to' => $filters['to'] ?? null, 'status' => $filters['status'] ?? null,
        ]);
        $title = self::LABELS[$type];
        $filename = 'گزارش-'.$title.'-اکسل.xlsx';

        return $xlsx->download($filename, $title, $result['columns'], $result['rows']);
    }

    public function export(Request $request, string $type, AuditLogger $audit)
    {
        abort_unless(array_key_exists($type, self::LABELS), 404);
        abort_unless($this->canViewType($request, $type), 403, 'برای خروجی این گزارش مجوز کافی ندارید.');
        $filters = $this->filters($request, $type);
        $result = match ($type) {
            'students' => $this->students($request, $filters),'registrations' => $this->registrations($request, $filters),'learning' => $this->learning($request, $filters),
            'exams' => $this->exams($request, $filters),'finance' => $this->finance($request, $filters),'communications' => $this->communications($request, $filters),
        };
        abort_if(count($result['rows']) > 5000 || ($result['summary']['truncated'] ?? false), 422, 'خروجی بیش از ۵۰۰۰ ردیف است؛ بازه یا فیلترها را محدود کنید.');
        $audit->record('report.exported', $request->attributes->get('organization')->id, null, ['report_type' => $type, 'row_count' => count($result['rows']), 'from' => $filters['from'] ?? null, 'to' => $filters['to'] ?? null, 'status' => $filters['status'] ?? null]);

        return response()->streamDownload(function () use ($result) {
            $out = fopen('php://output', 'w');
            fwrite($out, "\xEF\xBB\xBF");
            fputcsv($out, array_column($result['columns'], 'label'));
            foreach ($result['rows'] as $row) {
                fputcsv($out, array_map(fn ($column) => $this->safeCell((string) ($row[$column['key']] ?? '')), $result['columns']));
            }fclose($out);
        }, 'schoolyar-report-'.$type.'.csv', ['Content-Type' => 'text/csv; charset=UTF-8', 'X-Content-Type-Options' => 'nosniff', 'Cache-Control' => 'no-store, private']);
    }

    private function canViewType(Request $request, string $type): bool
    {
        $user = $request->user();
        $membership = $request->attributes->get('membership');
        $role = $membership?->role_key;
        $permissions = $membership?->permissions ?? [];
        $admin = $user->is_platform_admin || in_array($role, ['organization_admin', 'school_manager'], true);

        return match ($type) {
            'registrations' => $admin || (bool) (($permissions['registrations.approve'] ?? false) === true),
            'finance' => $admin || $role === 'finance' || (bool) (($permissions['finance.view_all'] ?? false) === true) || in_array($role, ['guardian', 'student'], true),
            'communications' => true,
            'students' => $admin || $role === 'teacher' || in_array($role, ['guardian', 'student'], true) || (bool) (($permissions['students.read'] ?? false) === true),
            'learning' => $admin || in_array($role, ['teacher', 'guardian', 'student'], true) || (bool) (($permissions['courses.manage'] ?? false) === true) || $this->hasAccessibleStudent($request),
            'exams' => $admin || in_array($role, ['teacher', 'guardian', 'student'], true) || (bool) (($permissions['exams.manage'] ?? false) === true) || $this->hasAccessibleStudent($request),
            default => false,
        };
    }

    private function hasAccessibleStudent(Request $request): bool
    {
        return $this->visibleStudents($request)->exists();
    }

    private function filters(Request $request, string $type): array
    {
        $filters = Validator::make($request->query(), [
            'from' => 'sometimes|nullable|date', 'to' => 'sometimes|nullable|date|after_or_equal:from', 'status' => 'sometimes|nullable|string|max:40',
            'student_id' => 'sometimes|nullable|ulid', 'course_id' => 'sometimes|nullable|ulid', 'exam_id' => 'sometimes|nullable|ulid',
        ])->validate();
        $statuses = match ($type) {
            'students' => ['active', 'pending'],'registrations' => ['pending', 'approved', 'changes_requested'],'exams' => ['in_progress', 'pending_grading', 'graded', 'cancelled'],'finance' => ['unpaid', 'partial', 'paid', 'processing'],'communications' => ['locked', 'unlocked'],default => []
        };
        if (! empty($filters['status'])) {
            abort_unless(in_array($filters['status'], $statuses, true), 422, 'وضعیت انتخاب‌شده برای این گزارش معتبر نیست.');
        }
        if (! empty($filters['student_id'])) {
            abort_unless(in_array($type, ['students', 'learning', 'exams', 'finance'], true), 422, 'فیلتر دانش‌آموز برای این گزارش پشتیبانی نمی‌شود.');
        }
        if (! empty($filters['course_id'])) {
            abort_unless($type === 'learning', 422, 'فیلتر دوره فقط برای گزارش پیشرفت قابل استفاده است.');
        }
        if (! empty($filters['exam_id'])) {
            abort_unless($type === 'exams', 422, 'فیلتر آزمون فقط برای گزارش آزمون قابل استفاده است.');
        }

        return $filters;
    }

    private function visibleCourses(Request $request)
    {
        $org = $request->attributes->get('organization');
        $user = $request->user();
        $membership = $request->attributes->get('membership');
        $role = $membership?->role_key;
        $manager = $user->is_platform_admin || in_array($role, ['organization_admin', 'school_manager'], true) || ($membership?->hasPermission('courses.manage') ?? false);
        $query = Course::where('organization_id', $org->id)->where('status', 'published');
        if ($manager) {
            return $query;
        }if ($role === 'teacher') {
            return $query->where('created_by', $user->id);
        }
        $students = $this->visibleStudents($request)->where('registration_status', 'active')->get(['id', 'grade']);
        $ids = $students->pluck('id');

        return $query->where(function ($q) use ($students, $ids) {
            $q->whereNull('audience')->orWhereJsonLength('audience', 0);
            foreach ($students as $student) {
                if ($student->grade) {
                    $q->orWhereJsonContains('audience', $student->grade);
                }$q->orWhereJsonContains('audience', $student->id);
            }if ($ids->isNotEmpty()) {
                $q->orWhereHas('enrollments', fn ($e) => $e->whereIn('student_id', $ids)->where('status', 'active'));
            }
        });
    }

    private function visibleExams(Request $request)
    {
        $org = $request->attributes->get('organization');
        $user = $request->user();
        $membership = $request->attributes->get('membership');
        $role = $membership?->role_key;
        $manager = $user->is_platform_admin || in_array($role, ['organization_admin', 'school_manager'], true) || ($membership?->hasPermission('exams.manage') ?? false);
        $query = Exam::where('organization_id', $org->id);
        if ($manager) {
            return $query;
        }if ($role === 'teacher') {
            return $query->where('created_by', $user->id);
        }
        $query->where('published', true);
        $students = $this->visibleStudents($request)->where('registration_status', 'active')->get(['id', 'grade']);
        $ids = $students->pluck('id');
        $grades = $students->pluck('grade')->filter()->unique();

        return $query->where(function ($q) use ($ids, $grades) {
            $q->whereNull('audience')->orWhereJsonLength('audience', 0);
            foreach ($ids as $id) {
                $q->orWhereJsonContains('audience', $id);
            }foreach ($grades as $grade) {
                $q->orWhereJsonContains('audience', $grade);
            }
        });
    }

    private function visibleStudents(Request $request)
    {
        $org = $request->attributes->get('organization');
        $user = $request->user();
        $membership = $request->attributes->get('membership');
        $role = $membership?->role_key;
        $canReadAll = $user->is_platform_admin || in_array($role, ['organization_admin', 'school_manager', 'teacher'], true) || ($membership?->hasPermission('students.read') ?? false);
        if ($canReadAll) {
            return Student::where('organization_id', $org->id);
        }

        return app(StudentAccessScope::class)->forActiveRole($org->id, $user, $membership);
    }

    private function dateRange($query, array $filters, string $column): void
    {
        if (! empty($filters['from'])) {
            $query->whereDate($column, '>=', $filters['from']);
        }
        if (! empty($filters['to'])) {
            $query->whereDate($column, '<=', $filters['to']);
        }
    }

    private function students(Request $request, array $filters): array
    {
        $membership = $request->attributes->get('membership');
        $canViewPending = $request->user()->is_platform_admin || in_array($membership?->role_key, ['organization_admin', 'school_manager'], true) || ($membership?->hasPermission('registrations.approve') ?? false);
        $query = $this->visibleStudents($request)->whereIn('registration_status', $canViewPending ? ['active', 'pending'] : ['active']);
        if (! empty($filters['student_id'])) {
            $query->whereKey($filters['student_id']);
        }if (! empty($filters['status'])) {
            $query->where('registration_status', $filters['status']);
        }$this->dateRange($query, $filters, 'created_at');
        $all = $query->orderBy('grade')->orderBy('last_name')->limit(5001)->get(['id', 'first_name', 'last_name', 'student_number', 'grade', 'registration_status', 'created_at']);
        $rows = $all->take(5000)->map(fn ($s) => ['student' => trim($s->first_name.' '.$s->last_name), 'student_number' => $s->student_number, 'grade' => $s->grade, 'status' => $s->registration_status, 'created_at' => $s->created_at?->toIso8601String()])->values()->all();

        return ['summary' => ['visible_students' => $all->count(), 'active' => $all->where('registration_status', 'active')->count(), 'pending' => $all->where('registration_status', 'pending')->count(), 'truncated' => $all->count() > 5000], 'columns' => $this->cols(['student' => 'دانش‌آموز', 'student_number' => 'شناسه دانش‌آموزی', 'grade' => 'پایه', 'status' => 'وضعیت', 'created_at' => 'تاریخ ایجاد']), 'rows' => $rows];
    }

    private function registrations(Request $request, array $filters): array
    {
        $org = $request->attributes->get('organization');
        $query = Family::where('organization_id', $org->id)->whereIn('registration_status', ['pending', 'approved', 'changes_requested', 'rejected']);
        if (! empty($filters['status'])) {
            $query->where('registration_status', $filters['status']);
        }$this->dateRange($query, $filters, 'created_at');
        $items = $query->withCount(['students' => fn ($q) => $q->where('organization_id', $org->id), 'documents' => fn ($q) => $q->where('organization_id', $org->id)])->orderByDesc('created_at')->limit(5001)->get(['id', 'title', 'registration_status', 'created_at', 'reviewed_at']);
        $counts = $items->groupBy('registration_status')->map->count();
        $rows = $items->take(5000)->map(fn ($f) => ['family_id' => $f->id, 'family' => $f->title, 'status' => $f->registration_status, 'students' => $f->students_count, 'documents' => $f->documents_count, 'created_at' => $f->created_at?->toIso8601String(), 'reviewed_at' => $f->reviewed_at?->toIso8601String()])->values()->all();

        return ['summary' => ['total' => $items->count(), 'pending' => $counts->get('pending', 0), 'approved' => $counts->get('approved', 0), 'changes_requested' => $counts->get('changes_requested', 0), 'truncated' => $items->count() > 5000], 'columns' => $this->cols(['family_id' => 'شناسه پرونده', 'family' => 'عنوان پرونده', 'status' => 'وضعیت', 'students' => 'تعداد دانش‌آموز', 'documents' => 'تعداد مدرک', 'created_at' => 'ثبت درخواست', 'reviewed_at' => 'آخرین بررسی']), 'rows' => $rows];
    }

    private function exams(Request $request, array $filters): array
    {
        $org = $request->attributes->get('organization');
        $user = $request->user();
        $membership = $request->attributes->get('membership');
        $role = $membership?->role_key;
        $manager = $user->is_platform_admin || in_array($role, ['organization_admin', 'school_manager'], true) || ($membership?->hasPermission('exams.manage') ?? false);
        $teacher = $role === 'teacher';
        $studentIds = $this->visibleStudents($request)->where('registration_status', 'active')->pluck('id');
        $query = ExamAttempt::whereHas('exam', function ($q) use ($org, $manager, $teacher, $user, $filters) {
            $q->where('organization_id', $org->id);
            if (! $manager && $teacher) {
                $q->where('created_by', $user->id);
            }if (! empty($filters['exam_id'])) {
                $q->whereKey($filters['exam_id']);
            }
        })->where(function ($q) use ($org) {
            $q->whereNull('student_id')->orWhereHas('student', fn ($student) => $student->where('organization_id', $org->id));
        })->with(['exam:id,title', 'student:id,first_name,last_name,student_number']);
        if (! $manager && ! $teacher) {
            $query->whereIn('student_id', $studentIds);
        }if (! empty($filters['student_id'])) {
            abort_unless($this->visibleStudents($request)->where('registration_status', 'active')->whereKey($filters['student_id'])->exists(), 403);
            $query->where('student_id', $filters['student_id']);
        }if (! empty($filters['status'])) {
            $query->where('status', $filters['status']);
        }$this->dateRange($query, $filters, 'started_at');
        $attempts = $query->orderByDesc('started_at')->limit(5001)->get();
        $rows = $attempts->take(5000)->map(function ($a) use ($manager) {
            $student = $a->student;

            return ['exam' => $a->exam?->title, 'student' => $student ? trim($student->first_name.' '.$student->last_name) : ($manager ? trim(($a->guest_first_name ?? '').' '.($a->guest_last_name ?? '')) : null), 'student_number' => $student?->student_number, 'attempt' => $a->attempt_number, 'status' => $a->status, 'score' => $a->score, 'started_at' => $a->started_at?->toIso8601String(), 'submitted_at' => $a->submitted_at?->toIso8601String()];
        })->values()->all();
        $graded = $attempts->where('status', 'graded');

        return ['summary' => ['attempts' => $attempts->count(), 'submitted' => $attempts->whereNotNull('submitted_at')->count(), 'graded' => $graded->count(), 'pending_grading' => $attempts->where('status', 'pending_grading')->count(), 'average_score' => $graded->isNotEmpty() ? round((float) $graded->avg('score'), 2) : null, 'truncated' => $attempts->count() > 5000], 'columns' => $this->cols(['exam' => 'آزمون', 'student' => 'شرکت‌کننده', 'student_number' => 'شناسه دانش‌آموزی', 'attempt' => 'شماره تلاش', 'status' => 'وضعیت', 'score' => 'نمره', 'started_at' => 'شروع', 'submitted_at' => 'ثبت نهایی']), 'rows' => $rows];
    }

    private function learning(Request $request, array $filters): array
    {
        $org = $request->attributes->get('organization');
        $user = $request->user();
        $membership = $request->attributes->get('membership');
        $role = $membership?->role_key;
        $manager = $user->is_platform_admin || in_array($role, ['organization_admin', 'school_manager'], true) || ($membership?->hasPermission('courses.manage') ?? false);
        $teacher = $role === 'teacher';
        $students = $this->visibleStudents($request)->where('registration_status', 'active')->get(['id', 'first_name', 'last_name', 'student_number', 'grade']);
        if (! empty($filters['student_id'])) {
            abort_unless($students->contains('id', $filters['student_id']), 403);
            $students = $students->where('id', $filters['student_id'])->values();
        }$studentIds = $students->pluck('id');
        $courses = Course::where('organization_id', $org->id)->where('status', 'published');
        if ($manager) {
            if (! empty($filters['course_id'])) {
                $courses->whereKey($filters['course_id']);
            }
        } elseif ($teacher) {
            $courses->where('created_by', $user->id);
            if (! empty($filters['course_id'])) {
                $courses->whereKey($filters['course_id']);
            }
        } else {
            $courses->where(function ($q) use ($students, $studentIds) {
                $q->whereNull('audience')->orWhereJsonLength('audience', 0);
                foreach ($students as $student) {
                    if ($student->grade) {
                        $q->orWhereJsonContains('audience', $student->grade);
                    }$q->orWhereJsonContains('audience', $student->id);
                }if ($studentIds->isNotEmpty()) {
                    $q->orWhereHas('enrollments', fn ($e) => $e->whereIn('student_id', $studentIds)->where('status', 'active'));
                }
            });
            if (! empty($filters['course_id'])) {
                $courses->whereKey($filters['course_id']);
            }
        }
        $courseList = $courses->with(['lessons' => fn ($q) => $q->where('is_published', true)])->orderBy('title')->limit(500)->get();
        $rows = [];
        $completionTotal = 0;
        $possibleTotal = 0;
        $activeEnrollmentTotal = 0;
        foreach ($courseList as $course) {
            $enrolled = CourseEnrollment::where('course_id', $course->id)->where('status', 'active')->whereHas('student', fn ($q) => $q->where('organization_id', $org->id))->when(! $manager && ! $teacher, fn ($q) => $q->whereIn('student_id', $studentIds))->get(['student_id']);
            $audience = $course->audience ?? [];
            $scopeIds = ($manager || $teacher) ? $enrolled->pluck('student_id') : $students->filter(fn ($student) => empty($audience) || in_array($student->id, $audience, true) || in_array($student->grade, $audience, true) || $enrolled->contains('student_id', $student->id))->pluck('id');
            $lessonIds = $course->lessons->pluck('id');
            $completed = $scopeIds->isEmpty() || $lessonIds->isEmpty() ? 0 : LessonProgress::whereIn('student_id', $scopeIds)->whereIn('lesson_id', $lessonIds)->whereNotNull('completed_at')->when(! empty($filters['from']), fn ($q) => $q->whereDate('updated_at', '>=', $filters['from']))->when(! empty($filters['to']), fn ($q) => $q->whereDate('updated_at', '<=', $filters['to']))->count();
            $possible = $scopeIds->count() * $lessonIds->count();
            $percent = $possible ? round($completed / $possible * 100, 1) : 0;
            $completionTotal += $completed;
            $possibleTotal += $possible;
            $activeEnrollmentTotal += $enrolled->count();
            $rows[] = ['course' => $course->title, 'status' => $course->status, 'active_enrollments' => $enrolled->count(), 'published_lessons' => $lessonIds->count(), 'completed_lesson_records' => $completed, 'completion_percent' => $percent];
        }

        return ['summary' => ['courses' => $courseList->count(), 'active_enrollments' => $activeEnrollmentTotal, 'completed_lesson_records' => $completionTotal, 'average_completion_percent' => $possibleTotal ? round($completionTotal / $possibleTotal * 100, 1) : 0], 'columns' => $this->cols(['course' => 'دوره', 'status' => 'وضعیت', 'active_enrollments' => 'ثبت‌نام فعال', 'published_lessons' => 'درس منتشرشده', 'completed_lesson_records' => 'ثبت تکمیل', 'completion_percent' => 'درصد پیشرفت']), 'rows' => $rows];
    }

    private function financeStudentIds(Request $request)
    {
        $org = $request->attributes->get('organization');
        $user = $request->user();
        $membership = $request->attributes->get('membership');
        $role = $membership?->role_key;
        $full = $user->is_platform_admin || in_array($role, ['organization_admin', 'school_manager', 'finance'], true) || ($membership?->hasPermission('finance.view_all') ?? false);
        $query = Student::where('organization_id', $org->id)->where('registration_status', 'active');
        if ($full) {
            return $query->whereIn('id', Invoice::where('organization_id', $org->id)->select('student_id'));
        }
        if ($role === 'student') {
            return $query->where('user_id', $user->id);
        }
        if ($role !== 'guardian') {
            return $query->whereRaw('1 = 0');
        }
        $familyIds = FamilyGuardian::where('user_id', $user->id)->where('is_deceased', false)->where('can_view_financials', true)->whereHas('family', fn ($q) => $q->where('organization_id', $org->id)->where('registration_status', 'approved'))->pluck('family_id');

        return $query->whereIn('family_id', $familyIds);
    }

    private function finance(Request $request, array $filters): array
    {
        $org = $request->attributes->get('organization');
        $membership = $request->attributes->get('membership');
        $role = $membership?->role_key;
        $full = $request->user()->is_platform_admin || in_array($role, ['organization_admin', 'school_manager', 'finance'], true) || ($membership?->hasPermission('finance.view_all') ?? false);
        $query = Invoice::where('organization_id', $org->id)->whereHas('student', fn ($q) => $q->where('organization_id', $org->id))->with(['student' => fn ($q) => $q->where('organization_id', $org->id)->select(['id', 'organization_id', 'first_name', 'last_name', 'student_number'])]);
        if (! $full) {
            $ids = $this->financeStudentIds($request)->pluck('id');
            $query->whereIn('student_id', $ids);
        }
        if (! empty($filters['student_id'])) {
            abort_unless($full || $this->financeStudentIds($request)->whereKey($filters['student_id'])->exists(), 403);
            $query->where('student_id', $filters['student_id']);
        }if (! empty($filters['status'])) {
            $query->where('status', $filters['status']);
        }$this->dateRange($query, $filters, 'created_at');
        $invoices = $query->orderByDesc('created_at')->limit(5001)->get(['id', 'student_id', 'number', 'title', 'amount_rial', 'paid_rial', 'due_date', 'status', 'created_at']);
        $rows = $invoices->take(5000)->map(fn ($i) => ['number' => $i->number, 'student' => $i->student ? trim($i->student->first_name.' '.$i->student->last_name) : null, 'student_number' => $i->student?->student_number, 'title' => $i->title, 'amount_rial' => $i->amount_rial, 'paid_rial' => $i->paid_rial, 'balance_rial' => max(0, $i->amount_rial - $i->paid_rial), 'status' => $i->status, 'due_date' => $i->due_date?->format('Y-m-d')])->values()->all();

        return ['summary' => ['invoices' => $invoices->count(), 'amount_rial' => $invoices->sum('amount_rial'), 'paid_rial' => $invoices->sum('paid_rial'), 'balance_rial' => max(0, $invoices->sum('amount_rial') - $invoices->sum('paid_rial')), 'truncated' => $invoices->count() > 5000], 'columns' => $this->cols(['number' => 'شماره فاکتور', 'student' => 'دانش‌آموز', 'student_number' => 'شناسه دانش‌آموزی', 'title' => 'شرح', 'amount_rial' => 'مبلغ (ریال)', 'paid_rial' => 'پرداخت‌شده (ریال)', 'balance_rial' => 'مانده (ریال)', 'status' => 'وضعیت', 'due_date' => 'سررسید']), 'rows' => $rows];
    }

    private function communications(Request $request, array $filters): array
    {
        $org = $request->attributes->get('organization');
        $user = $request->user();
        $membership = $request->attributes->get('membership');
        $role = $membership?->role_key;
        $platformAdmin = $user->is_platform_admin;
        $query = Conversation::where('organization_id', $org->id);
        if (! $platformAdmin) {
            $query->whereHas('members', fn ($q) => $q->where('users.id', $user->id));
        }if (! empty($filters['status'])) {
            abort_unless(in_array($filters['status'], ['locked', 'unlocked'], true), 422);
            $query->where('is_locked', $filters['status'] === 'locked');
        }if ($role === 'guardian') {
            $familyIds = FamilyGuardian::where('user_id', $user->id)->where('is_deceased', false)->whereHas('family', fn ($q) => $q->where('organization_id', $org->id)->where('registration_status', 'approved'))->pluck('family_id');
            $studentIds = Student::where('organization_id', $org->id)->where('registration_status', 'active')->whereIn('family_id', $familyIds)->pluck('id');
            $query->whereNull('classroom_id')->where(fn ($q) => $q->whereNull('student_id')->orWhereIn('student_id', $studentIds));
        } elseif ($role === 'student') {
            $studentIds = Student::where('organization_id', $org->id)->where('user_id', $user->id)->where('registration_status', 'active')->pluck('id');
            $classroomIds = StudentEnrollment::where('organization_id', $org->id)->whereIn('student_id', $studentIds)->where('status', 'active')->where(fn ($q) => $q->whereNull('starts_on')->orWhereDate('starts_on', '<=', today()))->where(fn ($q) => $q->whereNull('ends_on')->orWhereDate('ends_on', '>=', today()))->whereHas('classroom', fn ($q) => $q->where('organization_id', $org->id)->where('status', 'active'))->pluck('classroom_id')->filter()->unique();
            $query->where(fn ($q) => $q->whereNull('classroom_id')->orWhereIn('classroom_id', $classroomIds));
        } elseif ($role === 'teacher') {
            $classroomIds = Classroom::where('organization_id', $org->id)->where('status', 'active')->whereHas('teachers', fn ($q) => $q->where('users.id', $user->id)->whereHas('memberships', fn ($m) => $m->where('organization_id', $org->id)->where('role_key', 'teacher')->activeAt()))->pluck('id');
            $query->where(fn ($q) => $q->whereNull('classroom_id')->orWhereIn('classroom_id', $classroomIds));
        }$this->dateRange($query, $filters, 'conversations.created_at');
        $conversations = $query->withCount(['members', 'messages'])->orderByDesc('updated_at')->limit(5001)->get(['id', 'organization_id', 'type', 'title', 'student_id', 'created_by', 'is_locked', 'created_at', 'updated_at']);
        $rows = $conversations->take(5000)->map(fn ($c) => ['title' => $c->title ?: 'گفت‌وگوی بدون عنوان', 'type' => $c->type, 'members' => $c->members_count, 'messages' => $c->messages_count, 'is_locked' => $c->is_locked ? 'yes' : 'no', 'last_activity' => $c->updated_at?->toIso8601String()])->values()->all();
        $openReports = 0;
        if ($user->is_platform_admin || in_array($role, ['organization_admin', 'school_manager'], true) || ($membership?->hasPermission('comms.moderate') ?? false)) {
            $openReports = MessageReport::where('organization_id', $org->id)->where('status', 'open')->whereHas('conversation', fn ($conversation) => $conversation->where('organization_id', $org->id))->whereHas('message', fn ($message) => $message->whereHas('conversation', fn ($conversation) => $conversation->where('organization_id', $org->id)))->count();
        }

        return ['summary' => ['conversations' => $conversations->count(), 'messages' => $conversations->sum('messages_count'), 'locked' => $conversations->where('is_locked', true)->count(), 'open_reports' => $openReports, 'truncated' => $conversations->count() > 5000], 'columns' => $this->cols(['title' => 'گفت‌وگو', 'type' => 'نوع', 'members' => 'اعضا', 'messages' => 'پیام‌ها', 'is_locked' => 'قفل', 'last_activity' => 'آخرین فعالیت']), 'rows' => $rows];
    }

    private function cols(array $items): array
    {
        return collect($items)->map(fn ($label, $key) => ['key' => $key, 'label' => $label])->values()->all();
    }

    private function safeCell(string $value): string
    {
        if ($value === '') {
            return $value;
        }$first = ord($value[0]);
        $direct = str_contains('=+-@', $value[0]) || $first < 0x20;
        $afterWhitespace = preg_match('/^[\\p{Z}\\s]*[=+\\-@]/u', $value) === 1;

        return $direct || $afterWhitespace ? "'".$value : $value;
    }
}
