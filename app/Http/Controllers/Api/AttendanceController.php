<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\AttendanceRecord;
use App\Models\AttendanceSession;
use App\Models\AttendanceStatusDefinition;
use App\Models\Classroom;
use App\Models\FamilyGuardian;
use App\Models\OrganizationMembership;
use App\Models\Student;
use App\Services\AttendanceReportPresenter;
use App\Services\AuditLogger;
use App\Services\ClassroomRosterScope;
use App\Services\NotificationDispatcher;
use App\Services\PersianSpreadsheetExportService;
use App\Services\RepeatedAbsencePolicyService;
use App\Services\StudentAccessScope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class AttendanceController extends Controller
{
    private const BUILTIN_STATUS_LABELS = ['present' => 'حاضر', 'absent' => 'غایب', 'late' => 'با تأخیر', 'excused' => 'موجه'];

    private const BUILTIN_STATUSES = ['unmarked', 'present', 'absent', 'late', 'excused'];

    public function __construct(private readonly ClassroomRosterScope $rosterScope) {}

    public function classrooms(Request $request)
    {
        $organization = $request->attributes->get('organization');
        $membership = $request->attributes->get('membership');
        $role = $membership?->role_key;
        $query = Classroom::query()
            ->where('organization_id', $organization->id)
            ->where('status', 'active');

        if ($this->isSchoolManager($request) || $membership?->hasPermission('attendance.manage') || $membership?->hasPermission('attendance.view')) {
            // Tenant-wide access is an explicit school role or grantable capability.
        } elseif ($role === 'teacher') {
            $query->whereHas('teachers', fn ($teachers) => $teachers
                ->where('users.status', 'active')
                ->where('users.id', $request->user()->id)
                ->whereHas('memberships', fn ($memberships) => $memberships
                    ->where('organization_id', $organization->id)
                    ->where('role_key', 'teacher')
                    ->activeAt()));
        } else {
            abort(403, 'فهرست کلاس‌های حضورغیاب در دسترس نیست.');
        }

        $classrooms = $query->orderByDesc('academic_year')
            ->orderBy('grade')->orderBy('section_name')
            ->get(['id', 'academic_year', 'grade', 'field_of_study', 'section_name']);

        return response()->json(['data' => $classrooms->map(fn (Classroom $classroom) => $this->presentClassroom($classroom))])
            ->header('Cache-Control', 'no-store, private');
    }

    public function roll(Request $request)
    {
        $filters = $request->validate([
            'classroom_id' => 'required|ulid',
            'attendance_date' => 'required|date_format:Y-m-d',
            'period_number' => 'sometimes|integer|min:0|max:30',
        ]);
        $filters['period_number'] ??= 0;
        $organization = $request->attributes->get('organization');
        $classroom = Classroom::query()
            ->where('organization_id', $organization->id)
            ->where('status', 'active')
            ->whereKey($filters['classroom_id'])
            ->firstOrFail();

        $this->authorizeView($request, $classroom);
        $session = AttendanceSession::query()
            ->where('organization_id', $organization->id)
            ->where('classroom_id', $classroom->id)
            ->where('academic_year', $classroom->academic_year)
            ->whereDate('attendance_date', $filters['attendance_date'])
            ->where('period_number', $filters['period_number'])
            ->with('records:id,attendance_session_id,student_id,status,reason,marked_by')
            ->first();
        if ($session?->status === 'submitted') {
            $historicalIds = $session->records->pluck('student_id');
            $roster = Student::query()->where('organization_id', $organization->id)->whereIn('id', $historicalIds)
                ->orderBy('last_name')->orderBy('first_name')->get(['id', 'organization_id', 'first_name', 'last_name', 'student_number']);
        } else {
            $roster = $this->roster($organization->id, $classroom, $filters['attendance_date']);
        }
        $records = $session?->records->keyBy('student_id') ?? collect();
        $historicalCodes = $records->pluck('status')->reject(fn ($status) => in_array($status, self::BUILTIN_STATUSES, true))->unique()->values();
        $statusDefinitions = AttendanceStatusDefinition::where('organization_id', $organization->id)
            ->where(function ($query) use ($filters, $historicalCodes) {
                $query->where(function ($active) use ($filters) {
                    $active->where('status', 'active')->whereDate('effective_from', '<=', $filters['attendance_date'])
                        ->where(fn ($dates) => $dates->whereNull('effective_until')->orWhereDate('effective_until', '>=', $filters['attendance_date']));
                })->when($historicalCodes->isNotEmpty(), fn ($query) => $query->orWhereIn('code', $historicalCodes));
            })->orderBy('effective_from')->orderBy('label')->get(['code', 'label', 'classification', 'counts_as_opportunity', 'status', 'effective_from', 'effective_until']);
        $statusLabelMap = $statusDefinitions->pluck('label', 'code')->all() + self::BUILTIN_STATUS_LABELS;

        return response()->json([
            'classroom' => $this->presentClassroom($classroom),
            'session' => $session ? $this->presentSession($session) : null,
            'status_definitions' => $statusDefinitions->map(fn (AttendanceStatusDefinition $definition) => [
                'code' => $definition->code, 'label' => $definition->label, 'classification' => $definition->classification,
                'counts_as_opportunity' => $definition->counts_as_opportunity, 'status' => $definition->status, 'effective_from' => $definition->effective_from?->format('Y-m-d'),
                'effective_until' => $definition->effective_until?->format('Y-m-d'),
            ])->values(),
            'students' => $roster->map(fn (Student $student) => [
                'id' => $student->id,
                'name' => trim($student->first_name.' '.$student->last_name),
                'student_number' => $student->student_number,
                'status' => $records->get($student->id)?->status,
                'status_label' => $statusLabelMap[$records->get($student->id)?->status] ?? $records->get($student->id)?->status,
                'reason' => $records->get($student->id)?->reason,
            ])->values(),
        ])->header('Cache-Control', 'no-store, private');
    }

    public function saveRoll(Request $request, AuditLogger $audit, NotificationDispatcher $notifications, RepeatedAbsencePolicyService $repeatedAbsence)
    {
        $data = $request->validate([
            'classroom_id' => 'required|ulid',
            'attendance_date' => 'required|date_format:Y-m-d',
            'period_number' => 'sometimes|integer|min:0|max:30',
            'period_label' => 'sometimes|nullable|string|max:60',
            'status' => 'required|in:draft,submitted',
            'correction_reason' => 'sometimes|nullable|string|max:500',
            'records' => 'required|array|min:1|max:5000',
            'records.*.student_id' => 'required|ulid|distinct',
            'records.*.status' => 'required|string|max:40',
            'records.*.reason' => 'sometimes|nullable|string|max:250',
        ]);
        $data['period_number'] ??= 0;
        $organization = $request->attributes->get('organization');
        $classroom = Classroom::query()
            ->where('organization_id', $organization->id)
            ->where('status', 'active')
            ->whereKey($data['classroom_id'])
            ->firstOrFail();
        $this->authorizeManage($request, $classroom);

        $submittedFirstTime = false;
        $wasCreated = false;
        $saved = DB::transaction(function () use ($request, $organization, $classroom, $data, $audit, &$submittedFirstTime, &$wasCreated) {
            $submittedFirstTime = false;
            $wasCreated = false;
            $lockedClassroom = Classroom::query()
                ->where('organization_id', $organization->id)
                ->whereKey($classroom->id)
                ->lockForUpdate()
                ->firstOrFail();
            $this->lockActiveMembership($request, $organization->id);
            $this->authorizeManage($request, $lockedClassroom);
            $session = AttendanceSession::query()
                ->where('organization_id', $organization->id)
                ->where('classroom_id', $lockedClassroom->id)
                ->where('academic_year', $lockedClassroom->academic_year)
                ->whereDate('attendance_date', $data['attendance_date'])
                ->where('period_number', $data['period_number'])
                ->lockForUpdate()
                ->first();
            $wasSubmitted = $session?->status === 'submitted';
            $existingStatuses = $session?->records()->pluck('status', 'student_id') ?? collect();
            $this->validateStatusSelections($organization->id, $data['records'], $data['attendance_date'], $existingStatuses);
            if ($wasSubmitted) {
                $historicalIds = $session->records()->orderBy('student_id')->pluck('student_id');
                $roster = Student::query()->where('organization_id', $organization->id)->whereIn('id', $historicalIds)
                    ->orderBy('last_name')->orderBy('first_name')->get(['id', 'organization_id', 'first_name', 'last_name', 'student_number']);
            } else {
                $roster = $this->roster($organization->id, $lockedClassroom, $data['attendance_date']);
            }
            abort_if($roster->isEmpty(), 422, 'برای این تاریخ، کلاس دانش‌آموز فعالی در roster ثبت‌شده ندارد.');

            $submittedStudentIds = collect($data['records'])->pluck('student_id')->sort()->values();
            $rosterStudentIds = $roster->pluck('id')->sort()->values();
            abort_unless(
                $submittedStudentIds->all() === $rosterStudentIds->all(),
                422,
                'فهرست ثبت حضور باید دقیقاً با roster همان session برابر باشد؛ در session ثبت‌شده، roster زمان ثبت مبناست.',
            );
            if ($data['status'] === 'submitted') {
                abort_if(
                    collect($data['records'])->contains(fn (array $record) => $record['status'] === 'unmarked'),
                    422,
                    'پیش از ثبت نهایی، وضعیت همهٔ دانش‌آموزان را مشخص کنید.',
                );
            }

            if ($wasSubmitted) {
                abort_unless(
                    $this->canCorrectSubmitted($request),
                    403,
                    'پس از ثبت نهایی، اصلاح حضورغیاب فقط با مجوز مدیریت حضورغیاب انجام می‌شود.',
                );
                abort_if(
                    trim((string) ($data['correction_reason'] ?? '')) === '',
                    422,
                    'برای اصلاح حضورغیاب ثبت‌شده، دلیل اصلاح الزامی است.',
                );
            }

            if (! $session) {
                $wasCreated = true;
                $session = AttendanceSession::create([
                    'id' => (string) Str::ulid(),
                    'organization_id' => $organization->id,
                    'classroom_id' => $lockedClassroom->id,
                    'academic_year' => $lockedClassroom->academic_year,
                    'attendance_date' => $data['attendance_date'],
                    'period_number' => $data['period_number'],
                    'created_by' => $request->user()->id,
                    'status' => 'draft',
                ]);
            }

            $shouldSubmit = $wasSubmitted || $data['status'] === 'submitted';
            $session->fill([
                'period_label' => $data['period_label'] ?? null,
                'status' => $shouldSubmit ? 'submitted' : 'draft',
                'submitted_by' => $shouldSubmit ? $request->user()->id : null,
                'submitted_at' => $shouldSubmit ? ($session->submitted_at ?? now()) : null,
                'correction_reason' => $wasSubmitted ? trim($data['correction_reason']) : null,
            ])->save();
            $submittedFirstTime = ! $wasSubmitted && $shouldSubmit;

            $now = now();
            $rows = collect($data['records'])->map(fn (array $record) => [
                'id' => (string) Str::ulid(),
                'organization_id' => $organization->id,
                'attendance_session_id' => $session->id,
                'student_id' => $record['student_id'],
                'status' => $record['status'],
                'reason' => isset($record['reason']) ? trim($record['reason']) : null,
                'marked_by' => $request->user()->id,
                'created_at' => $now,
                'updated_at' => $now,
            ])->all();
            foreach (array_chunk($rows, 250) as $chunk) {
                AttendanceRecord::upsert(
                    $chunk,
                    ['attendance_session_id', 'student_id'],
                    ['status', 'reason', 'marked_by', 'updated_at'],
                );
            }

            $counts = collect($data['records'])->countBy('status')->all();
            $audit->record('attendance.roll_saved', $organization->id, $session, [
                'classroom_id' => $lockedClassroom->id,
                'attendance_date' => $data['attendance_date'],
                'period_number' => $data['period_number'],
                'session_status' => $session->status,
                'counts' => $counts,
                'correction_reason_present' => $wasSubmitted,
            ]);

            return $session->fresh()->load('records:id,attendance_session_id,student_id,status,reason,marked_by');
        }, 3);

        if ($submittedFirstTime) {
            try {
                $this->notifyGuardians($organization->id, $classroom, $data['attendance_date'], $saved, $notifications);
            } catch (\Throwable $exception) {
                report($exception);
            }
        }
        if ($saved->status === 'submitted') {
            try {
                $repeatedAbsence->processSubmittedSession($saved);
            } catch (\Throwable $exception) {
                report($exception);
            }
        }

        return response()->json(['session' => $this->presentSession($saved)], $wasCreated ? 201 : 200)
            ->header('Cache-Control', 'no-store, private');
    }

    public function report(Request $request)
    {
        $filters = $request->validate([
            'from' => 'required|date_format:Y-m-d',
            'to' => 'required|date_format:Y-m-d|after_or_equal:from',
            'classroom_id' => 'sometimes|nullable|ulid',
            'period_number' => 'sometimes|integer|min:0|max:30',
            'per_page' => 'sometimes|integer|min:1|max:100',
            'page' => 'sometimes|integer|min:1',
        ]);
        $organization = $request->attributes->get('organization');
        $membership = $request->attributes->get('membership');
        $classrooms = Classroom::query()->where('organization_id', $organization->id)->where('status', 'active');
        if (! $this->isSchoolManager($request) && ! $membership?->hasPermission('attendance.manage') && ! $membership?->hasPermission('attendance.view')) {
            abort_unless($membership?->role_key === 'teacher', 403, 'گزارش حضورغیاب در دسترس نیست.');
            $classrooms->whereHas('teachers', fn ($teachers) => $teachers
                ->where('users.status', 'active')
                ->where('users.id', $request->user()->id)
                ->whereHas('memberships', fn ($memberships) => $memberships
                    ->where('organization_id', $organization->id)
                    ->where('role_key', 'teacher')
                    ->activeAt()));
        }
        if (! empty($filters['classroom_id'])) {
            $classrooms->whereKey($filters['classroom_id']);
        }
        $classroomIds = $classrooms->pluck('id');
        if ($classroomIds->isEmpty()) {
            return response()->json(['data' => [], 'current_page' => 1, 'last_page' => 1, 'per_page' => $filters['per_page'] ?? 50, 'total' => 0])
                ->header('Cache-Control', 'no-store, private');
        }

        $query = DB::table('attendance_records as ar')
            ->join('attendance_sessions as s', 's.id', '=', 'ar.attendance_session_id')
            ->join('classrooms as c', 'c.id', '=', 's.classroom_id')
            ->join('students as st', 'st.id', '=', 'ar.student_id')
            ->leftJoin('attendance_status_definitions as asd', function ($join) use ($organization) {
                $join->on('asd.code', '=', 'ar.status')->where('asd.organization_id', '=', $organization->id);
            })
            ->where('ar.organization_id', $organization->id)
            ->where('s.organization_id', $organization->id)
            ->where('c.organization_id', $organization->id)
            ->where('st.organization_id', $organization->id)
            ->where('s.status', 'submitted')
            ->whereIn('s.classroom_id', $classroomIds)
            ->whereBetween('s.attendance_date', [$filters['from'], $filters['to']])
            ->when(isset($filters['period_number']), fn ($query) => $query->where('s.period_number', $filters['period_number']))
            ->select([
                'st.id as student_id', 'st.first_name', 'st.last_name', 'st.student_number',
                'c.id as classroom_id', 'c.grade', 'c.field_of_study', 'c.section_name',
            ])
            ->selectRaw('COUNT(*) as recorded_sessions')
            ->selectRaw("SUM(CASE WHEN COALESCE(asd.classification, ar.status) = 'absent' THEN 1 ELSE 0 END) as absent_count")
            ->selectRaw("COUNT(DISTINCT CASE WHEN COALESCE(asd.classification, ar.status) = 'absent' THEN s.attendance_date ELSE NULL END) as absent_days")
            ->selectRaw("SUM(CASE WHEN COALESCE(asd.classification, ar.status) = 'late' THEN 1 ELSE 0 END) as late_count")
            ->selectRaw("SUM(CASE WHEN COALESCE(asd.classification, ar.status) = 'excused' THEN 1 ELSE 0 END) as excused_count")
            ->selectRaw("SUM(CASE WHEN COALESCE(asd.classification, ar.status) = 'present' THEN 1 ELSE 0 END) as present_count")
            ->selectRaw("SUM(CASE WHEN COALESCE(asd.classification, ar.status) = 'neutral' THEN 1 ELSE 0 END) as neutral_count")
            ->groupBy('st.id', 'st.first_name', 'st.last_name', 'st.student_number', 'c.id', 'c.grade', 'c.field_of_study', 'c.section_name')
            ->orderByDesc('absent_count')->orderByDesc('late_count')->orderBy('st.last_name')->orderBy('st.first_name');
        $page = $query->paginate($filters['per_page'] ?? 50);
        $pageRows = $page->getCollection();
        $customCounts = collect();
        if ($pageRows->isNotEmpty()) {
            $studentIds = $pageRows->pluck('student_id')->unique()->values();
            $classroomIds = $pageRows->pluck('classroom_id')->unique()->values();
            $customCounts = DB::table('attendance_records as ar')
                ->join('attendance_sessions as s', 's.id', '=', 'ar.attendance_session_id')
                ->join('classrooms as c', 'c.id', '=', 's.classroom_id')
                ->join('attendance_status_definitions as asd', function ($join) use ($organization) {
                    $join->on('asd.code', '=', 'ar.status')->where('asd.organization_id', '=', $organization->id);
                })
                ->where('ar.organization_id', $organization->id)->where('s.organization_id', $organization->id)
                ->where('c.organization_id', $organization->id)->where('s.status', 'submitted')
                ->whereIn('s.classroom_id', $classroomIds)->whereIn('ar.student_id', $studentIds)
                ->whereBetween('s.attendance_date', [$filters['from'], $filters['to']])
                ->when(isset($filters['period_number']), fn ($query) => $query->where('s.period_number', $filters['period_number']))
                ->select(['ar.student_id', 's.classroom_id', 'asd.code', 'asd.label', 'asd.classification', 'asd.counts_as_opportunity'])
                ->selectRaw('COUNT(*) AS record_count')
                ->groupBy('ar.student_id', 's.classroom_id', 'asd.code', 'asd.label', 'asd.classification', 'asd.counts_as_opportunity')->get()
                ->groupBy(fn ($row) => $row->student_id.'|'.$row->classroom_id);
            $page->setCollection($pageRows->map(function ($row) use ($customCounts) {
                foreach (['recorded_sessions', 'absent_count', 'absent_days', 'late_count', 'excused_count', 'present_count', 'neutral_count'] as $countColumn) {
                    $row->{$countColumn} = (int) $row->{$countColumn};
                }
                $row->custom_status_counts = ($customCounts->get($row->student_id.'|'.$row->classroom_id) ?? collect())->map(fn ($status) => [
                    'code' => $status->code, 'label' => $status->label, 'classification' => $status->classification,
                    'counts_as_opportunity' => (bool) $status->counts_as_opportunity, 'count' => (int) $status->record_count,
                ])->values();

                return $row;
            }));
        }

        return response()->json($page)->header('Cache-Control', 'no-store, private');
    }

    public function reportXlsx(Request $request, PersianSpreadsheetExportService $xlsx, AttendanceReportPresenter $presenter, AuditLogger $audit)
    {
        $data = $this->allReportRows($request);
        $organization = $request->attributes->get('organization');
        $audit->record('attendance.report.exported_xlsx', $organization->id, null, ['row_count' => count($data['rows']), 'from' => $request->query('from'), 'to' => $request->query('to')]);

        return $xlsx->download('گزارش-حضور-و-غیاب.xlsx', 'گزارش تجمیعی حضور و غیاب', $presenter->columns(), $presenter->rows($data['rows']));
    }

    public function reportPrintData(Request $request, AttendanceReportPresenter $presenter, AuditLogger $audit)
    {
        $data = $this->allReportRows($request);
        $audit->record('attendance.report.print_data_viewed', $request->attributes->get('organization')->id, null, ['row_count' => count($data['rows'])]);

        return response()->json(['title' => 'گزارش تجمیعی حضور و غیاب', 'columns' => $presenter->columns(), 'rows' => $presenter->rows($data['rows']), 'total' => $data['total']])
            ->header('Cache-Control', 'no-store, private');
    }

    private function allReportRows(Request $request): array
    {
        $request->query->set('per_page', 100);
        $request->query->set('page', 1);
        $first = $this->report($request)->getData(true);
        $total = (int) ($first['total'] ?? count($first['data'] ?? []));
        abort_if($total > 5000, 422, 'خروجی بیش از ۵۰۰۰ ردیف است؛ بازه یا کلاس را محدود کنید.');
        $rows = collect($first['data'] ?? []);
        $lastPage = (int) ($first['last_page'] ?? 1);
        for ($page = 2; $page <= $lastPage; $page++) {
            $request->query->set('page', $page);
            $result = $this->report($request)->getData(true);
            $rows = $rows->concat($result['data'] ?? []);
        }

        return ['rows' => $rows->values()->all(), 'total' => $total];
    }

    public function mine(Request $request, StudentAccessScope $studentScope)
    {
        $filters = $request->validate([
            'student_id' => 'sometimes|nullable|ulid',
            'from' => 'sometimes|nullable|date_format:Y-m-d',
            'to' => 'sometimes|nullable|date_format:Y-m-d|after_or_equal:from',
            'per_page' => 'sometimes|integer|min:1|max:100',
        ]);
        $organization = $request->attributes->get('organization');
        $membership = $request->attributes->get('membership');
        abort_unless(in_array($membership?->role_key, ['student', 'guardian'], true), 403);
        $visibleStudents = $studentScope->forActiveRole($organization->id, $request->user(), $membership)
            ->where('registration_status', 'active');
        if (! empty($filters['student_id'])) {
            abort_unless($visibleStudents->whereKey($filters['student_id'])->exists(), 403, 'این دانش‌آموز به حساب شما مرتبط نیست.');
            $visibleStudents->whereKey($filters['student_id']);
        }
        $studentIds = $visibleStudents->pluck('id');
        $query = AttendanceRecord::query()
            ->leftJoin('attendance_status_definitions as asd', function ($join) use ($organization) {
                $join->on('asd.code', '=', 'attendance_records.status')->where('asd.organization_id', '=', $organization->id);
            })
            ->select('attendance_records.*', 'asd.label as custom_status_label')
            ->where('attendance_records.organization_id', $organization->id)
            ->whereIn('attendance_records.student_id', $studentIds)
            ->whereHas('session', function (Builder $sessions) use ($organization, $filters): void {
                $sessions->where('organization_id', $organization->id)->where('status', 'submitted')
                    ->when(! empty($filters['from']), fn (Builder $query) => $query->whereDate('attendance_date', '>=', $filters['from']))
                    ->when(! empty($filters['to']), fn (Builder $query) => $query->whereDate('attendance_date', '<=', $filters['to']));
            })
            ->with([
                'session:id,organization_id,classroom_id,academic_year,attendance_date,period_number,period_label,status',
                'session.classroom:id,organization_id,grade,field_of_study,section_name',
                'student:id,organization_id,first_name,last_name,student_number',
            ])
            ->orderByDesc('attendance_records.created_at');
        $page = $query->paginate($filters['per_page'] ?? 50)->through(fn (AttendanceRecord $record) => [
            'id' => $record->id,
            'status' => $record->status,
            'status_label' => $record->custom_status_label ?? self::BUILTIN_STATUS_LABELS[$record->status] ?? $record->status,
            'student' => [
                'id' => $record->student->id,
                'first_name' => $record->student->first_name,
                'last_name' => $record->student->last_name,
            ],
            'session' => [
                'attendance_date' => $record->session->attendance_date?->format('Y-m-d'),
                'period_number' => $record->session->period_number,
                'period_label' => $record->session->period_label,
                'classroom' => [
                    'grade' => $record->session->classroom?->grade,
                    'section_name' => $record->session->classroom?->section_name,
                ],
            ],
        ]);

        return response()->json($page)->header('Cache-Control', 'no-store, private');
    }

    private function validateStatusSelections(string $organizationId, array $records, string $attendanceDate, $existingStatuses): void
    {
        $customCodes = collect($records)->pluck('status')->reject(fn ($status) => in_array($status, self::BUILTIN_STATUSES, true))->unique()->values();
        if ($customCodes->isEmpty()) {
            return;
        }
        $definitions = AttendanceStatusDefinition::where('organization_id', $organizationId)->whereIn('code', $customCodes)->get()->keyBy('code');
        foreach ($records as $record) {
            $code = $record['status'];
            if (in_array($code, self::BUILTIN_STATUSES, true)) {
                continue;
            }
            $definition = $definitions->get($code);
            abort_unless($definition, 422, 'وضعیت سفارشی برای این مدرسه تعریف نشده است.');
            $effective = $definition->effective_from->format('Y-m-d') <= $attendanceDate
                && (! $definition->effective_until || $definition->effective_until->format('Y-m-d') >= $attendanceDate);
            $unchangedHistoricalValue = (string) $existingStatuses->get($record['student_id']) === (string) $code;
            abort_unless(($definition->status === 'active' && $effective) || $unchangedHistoricalValue, 422, 'وضعیت سفارشی بازنشسته/خارج از بازهٔ اعتبار است؛ فقط مقدار تاریخیِ بدون تغییر قابل حفظ است.');
        }
    }

    private function roster(string $organizationId, Classroom $classroom, string $date)
    {
        return $this->rosterScope->activeStudents($organizationId, $classroom, $date)
            ->get(['id', 'organization_id', 'first_name', 'last_name', 'student_number']);
    }

    private function lockActiveMembership(Request $request, string $organizationId): void
    {
        $membership = $request->attributes->get('membership');
        if (! $membership) {
            abort_unless($request->user()->is_platform_admin, 403);

            return;
        }

        $active = OrganizationMembership::query()
            ->whereKey($membership->id)
            ->where('organization_id', $organizationId)
            ->where('user_id', $request->user()->id)
            ->where('role_key', $membership->role_key)
            ->activeAt()
            ->lockForUpdate()
            ->first();
        abort_unless($active, 403, 'عضویت یا نقش فعال شما تغییر کرده است.');
        $request->attributes->set('membership', $active);
    }

    private function authorizeView(Request $request, Classroom $classroom): void
    {
        abort_unless($this->canViewClassroom($request, $classroom), 403, 'مشاهدهٔ حضورغیاب این کلاس مجاز نیست.');
    }

    private function authorizeManage(Request $request, Classroom $classroom): void
    {
        abort_unless($this->canManageClassroom($request, $classroom), 403, 'ثبت حضورغیاب این کلاس مجاز نیست.');
    }

    private function canViewClassroom(Request $request, Classroom $classroom): bool
    {
        $membership = $request->attributes->get('membership');
        if ($this->isSchoolManager($request) || $membership?->hasPermission('attendance.manage') || $membership?->hasPermission('attendance.view')) {
            return true;
        }

        return $this->isAssignedTeacher($request, $classroom);
    }

    private function canManageClassroom(Request $request, Classroom $classroom): bool
    {
        $membership = $request->attributes->get('membership');
        if ($this->isSchoolManager($request) || $membership?->hasPermission('attendance.manage')) {
            return true;
        }

        return $this->isAssignedTeacher($request, $classroom);
    }

    private function canCorrectSubmitted(Request $request): bool
    {
        $membership = $request->attributes->get('membership');

        return $this->isSchoolManager($request) || $membership?->hasPermission('attendance.manage');
    }

    private function isSchoolManager(Request $request): bool
    {
        $membership = $request->attributes->get('membership');

        return $request->user()->is_platform_admin
            || in_array($membership?->role_key, ['organization_admin', 'school_manager'], true);
    }

    private function isAssignedTeacher(Request $request, Classroom $classroom): bool
    {
        $membership = $request->attributes->get('membership');
        if ($membership?->role_key !== 'teacher') {
            return false;
        }

        return $classroom->teachers()
            ->where('users.id', $request->user()->id)
            ->whereHas('memberships', fn (Builder $memberships) => $memberships
                ->where('organization_id', $classroom->organization_id)
                ->where('role_key', 'teacher')
                ->activeAt())
            ->exists();
    }

    private function presentClassroom(Classroom $classroom): array
    {
        return [
            'id' => $classroom->id,
            'academic_year' => $classroom->academic_year,
            'grade' => $classroom->grade,
            'field_of_study' => $classroom->field_of_study,
            'section_name' => $classroom->section_name,
            'label' => trim($classroom->grade.' '.$classroom->field_of_study.' '.$classroom->section_name),
        ];
    }

    private function presentSession(AttendanceSession $session): array
    {
        return [
            'id' => $session->id,
            'classroom_id' => $session->classroom_id,
            'academic_year' => $session->academic_year,
            'attendance_date' => $session->attendance_date?->format('Y-m-d'),
            'period_number' => $session->period_number,
            'period_label' => $session->period_label,
            'status' => $session->status,
            'submitted_at' => $session->submitted_at?->toIso8601String(),
            'correction_reason' => $session->correction_reason,
        ];
    }

    private function notifyGuardians(string $organizationId, Classroom $classroom, string $date, AttendanceSession $session, NotificationDispatcher $notifications): void
    {
        $customDefinitions = AttendanceStatusDefinition::where('organization_id', $organizationId)
            ->whereIn('code', $session->records->pluck('status')->unique())
            ->get(['code', 'label', 'classification'])->keyBy('code');
        $absentRecords = $session->records->filter(function (AttendanceRecord $record) use ($customDefinitions) {
            $classification = $customDefinitions->get($record->status)?->classification ?? $record->status;

            return in_array($classification, ['absent', 'late'], true);
        });
        if ($absentRecords->isEmpty()) {
            return;
        }
        $students = Student::query()
            ->where('organization_id', $organizationId)
            ->whereIn('id', $absentRecords->pluck('student_id'))
            ->get(['id', 'family_id', 'first_name', 'last_name'])
            ->keyBy('id');
        $familyIds = $students->pluck('family_id')->filter()->unique();
        $guardians = FamilyGuardian::query()
            ->whereIn('family_id', $familyIds)
            ->whereNotNull('user_id')
            ->where('is_deceased', false)
            ->whereHas('family', fn (Builder $family) => $family
                ->where('organization_id', $organizationId)
                ->where('registration_status', 'approved'))
            ->with('user')
            ->get()
            ->filter(fn (FamilyGuardian $guardian) => $guardian->user?->status === 'active');

        foreach ($absentRecords as $record) {
            $student = $students->get($record->student_id);
            if (! $student) {
                continue;
            }
            $definition = $customDefinitions->get($record->status);
            $classification = $definition?->classification ?? $record->status;
            $eventKey = $classification === 'late' ? 'attendance.late' : 'attendance.absent';
            $statusText = $definition
                ? 'با وضعیت «'.$definition->label.'» ثبت شده'
                : ($classification === 'late' ? 'با تأخیر حاضر شده' : 'غایب ثبت شده');
            foreach ($guardians->where('family_id', $student->family_id) as $guardian) {
                $notifications->notify(
                    $guardian->user,
                    $session->organization,
                    $eventKey,
                    'گزارش حضور و غیاب',
                    trim($student->first_name.' '.$student->last_name).' در تاریخ '.$date.' '.$statusText.'.',
                    ['attendance_session_id' => $session->id, 'student_id' => $student->id, 'status' => $record->status],
                    'guardian',
                );
            }
        }
    }
}
