<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Classroom;
use App\Models\DisciplinaryAppeal;
use App\Models\DisciplinaryRecord;
use App\Models\DisciplineVisibilityPolicy;
use App\Models\Organization;
use App\Models\Student;
use App\Models\StudentEnrollment;
use App\Services\AuditLogger;
use App\Services\PersianSpreadsheetExportService;
use App\Services\StudentAccessScope;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class DisciplineController extends Controller
{
    private const ROLES = ['teacher', 'staff', 'finance', 'guardian', 'student'];

    private const FIELDS = ['student_identity', 'classroom', 'summary', 'details', 'action_taken', 'follow_up_on', 'created_at'];

    public function visibility(Request $request)
    {
        $this->authorizeManage($request);
        $organization = $request->attributes->get('organization');
        $policy = DisciplineVisibilityPolicy::where('organization_id', $organization->id)->first();

        return response()->json([
            'role_visibility' => $policy?->role_visibility ?? $this->defaults(),
            'field_visibility' => $policy?->field_visibility ?? $this->defaultFields(),
            'role_categories' => $policy?->role_categories ?? $this->defaultCategories(),
            'available_categories' => DisciplinaryRecord::where('organization_id', $organization->id)->select('category')->distinct()->orderBy('category')->limit(100)->pluck('category'),
            'configured' => (bool) $policy,
            'locked_roles' => ['organization_admin' => 'full', 'school_manager' => 'full', 'platform_admin' => 'full'],
        ])->header('Cache-Control', 'no-store, private');
    }

    public function studentOptions(Request $request)
    {
        $this->authorizeManage($request);
        $filters = $request->validate(['q' => 'required|string|min:2|max:120', 'page' => 'sometimes|integer|min:1']);
        $organization = $request->attributes->get('organization');
        $term = trim($filters['q']);
        $students = Student::where('organization_id', $organization->id)->where('registration_status', 'active')
            ->where(fn ($query) => $query->where('first_name', 'like', '%'.$term.'%')->orWhere('last_name', 'like', '%'.$term.'%')->orWhere('student_number', 'like', '%'.$term.'%'))
            ->orderBy('last_name')->orderBy('first_name')->paginate(50, ['id', 'first_name', 'last_name', 'student_number', 'grade']);
        $students->getCollection()->transform(fn ($student) => ['id' => $student->id, 'label' => trim($student->first_name.' '.$student->last_name), 'detail' => $student->student_number, 'grade' => $student->grade]);

        return response()->json($students)->header('Cache-Control', 'no-store, private');
    }

    public function saveVisibility(Request $request, AuditLogger $audit)
    {
        $this->authorizeManage($request);
        $rules = [];
        foreach (self::ROLES as $role) {
            $rules['role_visibility.'.$role] = 'required|in:none,summary,full';
            foreach (self::FIELDS as $field) {
                $rules['field_visibility.'.$role.'.'.$field] = 'required|boolean';
            }
            $rules['role_categories.'.$role] = 'present|array|max:100';
            $rules['role_categories.'.$role.'.*'] = 'string|max:60|distinct';
        }
        $data = $request->validate($rules);
        $organization = $request->attributes->get('organization');
        $visibility = collect(self::ROLES)->mapWithKeys(fn ($role) => [$role => $data['role_visibility'][$role]])->all();
        $defaultFields = $this->defaultFields();
        $fieldVisibility = collect(self::ROLES)->mapWithKeys(fn ($role) => [$role => collect(self::FIELDS)->mapWithKeys(fn ($field) => [$field => (bool) ($data['field_visibility'][$role][$field] ?? $defaultFields[$role][$field])])->all()])->all();
        $roleCategories = collect(self::ROLES)->mapWithKeys(fn ($role) => [$role => array_values(array_unique(array_map('trim', $data['role_categories'][$role] ?? ['*'])))])->all();
        $policy = DB::transaction(function () use ($organization, $request, $visibility, $fieldVisibility, $roleCategories, $audit) {
            Organization::whereKey($organization->id)->lockForUpdate()->firstOrFail();
            $policy = DisciplineVisibilityPolicy::where('organization_id', $organization->id)->lockForUpdate()->first();
            if (! $policy) {
                $policy = DisciplineVisibilityPolicy::create(['id' => (string) Str::ulid(), 'organization_id' => $organization->id, 'role_visibility' => $visibility, 'field_visibility' => $fieldVisibility, 'role_categories' => $roleCategories, 'updated_by' => $request->user()->id]);
            } else {
                $policy->update(['role_visibility' => $visibility, 'field_visibility' => $fieldVisibility, 'role_categories' => $roleCategories, 'updated_by' => $request->user()->id]);
            }
            $audit->record('discipline.visibility_policy.updated', $organization->id, $policy, ['roles' => array_keys($visibility), 'field_policy_roles' => array_keys($fieldVisibility), 'category_policy_roles' => array_keys($roleCategories)]);

            return $policy->fresh();
        }, 3);

        return response()->json(['role_visibility' => $policy->role_visibility, 'field_visibility' => $policy->field_visibility, 'role_categories' => $policy->role_categories, 'configured' => true])->header('Cache-Control', 'no-store, private');
    }

    public function index(Request $request, StudentAccessScope $studentScope, AuditLogger $audit)
    {
        $filters = $request->validate([
            'student_id' => 'sometimes|nullable|ulid',
            'status' => 'sometimes|in:open,follow_up,closed,archived',
            'from' => 'sometimes|nullable|date_format:Y-m-d',
            'to' => 'sometimes|nullable|date_format:Y-m-d|after_or_equal:from',
            'page' => 'sometimes|integer|min:1',
        ]);
        $organization = $request->attributes->get('organization');
        $membership = $request->attributes->get('membership');
        $role = $membership?->role_key ?? 'platform_admin';
        $manager = $this->isManager($request);
        $policy = DisciplineVisibilityPolicy::where('organization_id', $organization->id)->first();
        $levels = $policy?->role_visibility ?? $this->defaults();
        $level = $manager ? 'full' : ($levels[$role] ?? 'none');
        abort_if($level === 'none', 403, 'مشاهدهٔ پروندهٔ انضباطی برای نقش شما فعال نیست.');
        $policyFieldVisibility = $policy?->field_visibility ?? [];
        $policyRoleCategories = $policy?->role_categories ?? [];
        $fields = $manager ? $this->defaultFields()['teacher'] : ($policyFieldVisibility[$role] ?? $this->defaultFields()[$role] ?? []);
        $categories = $manager ? ['*'] : ($policyRoleCategories[$role] ?? ['*']);

        $query = DisciplinaryRecord::query()->where('organization_id', $organization->id)
            ->whereHas('student', fn ($students) => $students->where('organization_id', $organization->id));
        if (! $manager && ! in_array('*', $categories, true)) {
            $query->whereIn('category', $categories);
        }
        if (! $manager) {
            if ($role === 'teacher') {
                $query->whereNotNull('classroom_id')->whereHas('classroom.teachers', fn ($teachers) => $teachers
                    ->where('users.id', $request->user()->id)->where('users.status', 'active')
                    ->whereHas('memberships', fn ($memberships) => $memberships->where('organization_id', $organization->id)->where('role_key', 'teacher')->activeAt()));
            } elseif (in_array($role, ['student', 'guardian'], true)) {
                $query->whereIn('student_id', $studentScope->forActiveRole($organization->id, $request->user(), $membership)->select('students.id'));
            }
        }
        if (! empty($filters['student_id'])) {
            $query->where('student_id', $filters['student_id']);
        }
        if (($filters['status'] ?? null) === 'archived') {
            abort_unless($manager || ($membership?->hasPermission('discipline.manage') ?? false), 403, 'فقط مدیر یا دارندهٔ مجوز مدیریت می‌تواند بایگانی را مشاهده کند.');
            $query->whereNotNull('archived_at');
        } else {
            $query->whereNull('archived_at');
            if (! empty($filters['status'])) {
                $query->where('status', $filters['status']);
            }
        }
        if (! empty($filters['from'])) {
            $query->whereDate('incident_date', '>=', $filters['from']);
        }
        if (! empty($filters['to'])) {
            $query->whereDate('incident_date', '<=', $filters['to']);
        }

        $page = $query->with([
            'student' => fn ($students) => $students->where('organization_id', $organization->id)->select('id', 'organization_id', 'first_name', 'last_name', 'student_number'),
            'classroom' => fn ($classrooms) => $classrooms->where('organization_id', $organization->id)->select('id', 'organization_id', 'grade', 'section_name'),
        ])
            ->orderByDesc('incident_date')->orderByDesc('created_at')->paginate(50);
        $page->getCollection()->transform(fn (DisciplinaryRecord $record) => $this->present($record, $level, $fields));
        $audit->record('discipline.records.viewed', $organization->id, null, ['role' => $role, 'visibility' => $level, 'record_count' => $page->count()]);

        return response()->json($page)->header('Cache-Control', 'no-store, private');
    }

    public function export(Request $request, AuditLogger $audit)
    {
        $this->authorizeManage($request);
        $filters = $request->validate([
            'student_id' => 'sometimes|nullable|ulid',
            'status' => 'sometimes|in:open,follow_up,closed',
            'from' => 'sometimes|nullable|date_format:Y-m-d',
            'to' => 'sometimes|nullable|date_format:Y-m-d|after_or_equal:from',
        ]);
        $organization = $request->attributes->get('organization');
        $query = DisciplinaryRecord::query()->where('organization_id', $organization->id)->whereNull('archived_at')
            ->whereHas('student', fn ($students) => $students->where('organization_id', $organization->id))
            ->when(! empty($filters['student_id']), fn ($builder) => $builder->where('student_id', $filters['student_id']))
            ->when(! empty($filters['status']), fn ($builder) => $builder->where('status', $filters['status']))
            ->when(! empty($filters['from']), fn ($builder) => $builder->whereDate('incident_date', '>=', $filters['from']))
            ->when(! empty($filters['to']), fn ($builder) => $builder->whereDate('incident_date', '<=', $filters['to']));
        $recordCount = (clone $query)->count();
        abort_if($recordCount > 5000, 422, 'خروجی بیش از ۵۰۰۰ پرونده است؛ ابتدا فیلتر کنید.');
        $audit->record('discipline.records.exported', $organization->id, null, [
            'record_count' => $recordCount, 'status' => $filters['status'] ?? null,
            'from' => $filters['from'] ?? null, 'to' => $filters['to'] ?? null,
            'student_filter' => ! empty($filters['student_id']),
        ]);

        return response()->streamDownload(function () use ($query, $organization) {
            $output = fopen('php://output', 'wb');
            fwrite($output, "\xEF\xBB\xBF");
            $headers = ['تاریخ رخداد', 'شماره دانش‌آموزی', 'نام دانش‌آموز', 'کلاس', 'دسته', 'عنوان', 'شرح', 'اقدام انجام‌شده', 'وضعیت', 'پیگیری تا'];
            fputcsv($output, $this->safeCsvRow($headers), ',', '"', '');
            $records = $query->with([
                'student' => fn ($students) => $students->where('organization_id', $organization->id)->select('id', 'organization_id', 'first_name', 'last_name', 'student_number'),
                'classroom' => fn ($classrooms) => $classrooms->where('organization_id', $organization->id)->select('id', 'organization_id', 'grade', 'section_name'),
            ])->lazyById(500);
            foreach ($records as $record) {
                $values = [
                    $record->incident_date?->format('Y-m-d'), $record->student?->student_number,
                    $record->student ? trim($record->student->first_name.' '.$record->student->last_name) : '',
                    $record->classroom ? trim($record->classroom->grade.' '.$record->classroom->section_name) : '',
                    $record->category, $record->summary, $record->details, $record->action_taken,
                    $record->status, $record->follow_up_on?->format('Y-m-d'),
                ];
                fputcsv($output, $this->safeCsvRow($values), ',', '"', '');
            }
            fclose($output);
        }, 'schoolyar-discipline-records.csv', [
            'Content-Type' => 'text/csv; charset=UTF-8',
            'Cache-Control' => 'no-store, private',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    public function exportXlsx(Request $request, PersianSpreadsheetExportService $xlsx, AuditLogger $audit)
    {
        $this->authorizeManage($request);
        $filters = $request->validate([
            'student_id' => 'sometimes|nullable|ulid', 'status' => 'sometimes|in:open,follow_up,closed',
            'from' => 'sometimes|nullable|date_format:Y-m-d', 'to' => 'sometimes|nullable|date_format:Y-m-d|after_or_equal:from',
        ]);
        $organization = $request->attributes->get('organization');
        $query = DisciplinaryRecord::query()->where('organization_id', $organization->id)->whereNull('archived_at')
            ->whereHas('student', fn ($students) => $students->where('organization_id', $organization->id))
            ->when(! empty($filters['student_id']), fn ($builder) => $builder->where('student_id', $filters['student_id']))
            ->when(! empty($filters['status']), fn ($builder) => $builder->where('status', $filters['status']))
            ->when(! empty($filters['from']), fn ($builder) => $builder->whereDate('incident_date', '>=', $filters['from']))
            ->when(! empty($filters['to']), fn ($builder) => $builder->whereDate('incident_date', '<=', $filters['to']));
        $recordCount = (clone $query)->count();
        abort_if($recordCount > 5000, 422, 'خروجی بیش از ۵۰۰۰ پرونده است؛ ابتدا فیلتر کنید.');
        $records = $query->with([
            'student' => fn ($students) => $students->where('organization_id', $organization->id)->select('id', 'organization_id', 'first_name', 'last_name', 'student_number'),
            'classroom' => fn ($classrooms) => $classrooms->where('organization_id', $organization->id)->select('id', 'organization_id', 'grade', 'section_name'),
        ])->orderByDesc('incident_date')->orderByDesc('created_at')->get();
        $audit->record('discipline.records.exported_xlsx', $organization->id, null, ['record_count' => $recordCount, 'status' => $filters['status'] ?? null, 'from' => $filters['from'] ?? null, 'to' => $filters['to'] ?? null, 'student_filter' => ! empty($filters['student_id'])]);
        $columns = [
            ['key' => 'incident_date', 'label' => 'تاریخ رخداد'], ['key' => 'student_number', 'label' => 'شماره دانش‌آموزی'],
            ['key' => 'student_name', 'label' => 'نام دانش‌آموز'], ['key' => 'classroom', 'label' => 'کلاس'],
            ['key' => 'category', 'label' => 'دسته'], ['key' => 'summary', 'label' => 'عنوان'],
            ['key' => 'details', 'label' => 'شرح'], ['key' => 'action_taken', 'label' => 'اقدام انجام‌شده'],
            ['key' => 'status', 'label' => 'وضعیت'], ['key' => 'follow_up_on', 'label' => 'پیگیری تا'],
        ];
        $rows = $records->map(fn (DisciplinaryRecord $record) => [
            'incident_date' => $record->incident_date?->format('Y-m-d'), 'student_number' => $record->student?->student_number,
            'student_name' => $record->student ? trim($record->student->first_name.' '.$record->student->last_name) : '',
            'classroom' => $record->classroom ? trim($record->classroom->grade.' '.$record->classroom->section_name) : '',
            'category' => $record->category, 'summary' => $record->summary, 'details' => $record->details,
            'action_taken' => $record->action_taken, 'status' => $record->status, 'follow_up_on' => $record->follow_up_on?->format('Y-m-d'),
        ])->all();

        return $xlsx->download('گزارش-پرونده‌های-انضباطی.xlsx', 'گزارش پرونده‌های انضباطی', $columns, $rows);
    }

    public function printData(Request $request, AuditLogger $audit)
    {
        $this->authorizeManage($request);
        $filters = $request->validate(['student_id' => 'sometimes|nullable|ulid', 'status' => 'sometimes|in:open,follow_up,closed', 'from' => 'sometimes|nullable|date_format:Y-m-d', 'to' => 'sometimes|nullable|date_format:Y-m-d|after_or_equal:from']);
        $organization = $request->attributes->get('organization');
        $query = DisciplinaryRecord::query()->where('organization_id', $organization->id)->whereNull('archived_at')
            ->whereHas('student', fn ($students) => $students->where('organization_id', $organization->id))
            ->when(! empty($filters['student_id']), fn ($builder) => $builder->where('student_id', $filters['student_id']))
            ->when(! empty($filters['status']), fn ($builder) => $builder->where('status', $filters['status']))
            ->when(! empty($filters['from']), fn ($builder) => $builder->whereDate('incident_date', '>=', $filters['from']))
            ->when(! empty($filters['to']), fn ($builder) => $builder->whereDate('incident_date', '<=', $filters['to']));
        $total = (clone $query)->count();
        abort_if($total > 5000, 422, 'گزارش چاپی بیش از ۵۰۰۰ پرونده است؛ ابتدا بازه یا فیلتر را محدود کنید.');
        $records = $query->with([
            'student' => fn ($students) => $students->where('organization_id', $organization->id)->select('id', 'organization_id', 'first_name', 'last_name', 'student_number'),
            'classroom' => fn ($classrooms) => $classrooms->where('organization_id', $organization->id)->select('id', 'organization_id', 'grade', 'section_name'),
        ])->orderByDesc('incident_date')->orderByDesc('created_at')->get();
        $audit->record('discipline.records.print_data_viewed', $organization->id, null, ['record_count' => $total]);
        $columns = [
            ['key' => 'incident_date', 'label' => 'تاریخ رخداد'], ['key' => 'student_number', 'label' => 'شماره دانش‌آموزی'],
            ['key' => 'student_name', 'label' => 'نام دانش‌آموز'], ['key' => 'classroom', 'label' => 'کلاس'],
            ['key' => 'category', 'label' => 'دسته'], ['key' => 'summary', 'label' => 'عنوان'], ['key' => 'details', 'label' => 'شرح'],
            ['key' => 'action_taken', 'label' => 'اقدام انجام‌شده'], ['key' => 'status', 'label' => 'وضعیت'], ['key' => 'follow_up_on', 'label' => 'پیگیری تا'],
        ];
        $rows = $records->map(fn (DisciplinaryRecord $record) => [
            'incident_date' => $record->incident_date?->format('Y-m-d'), 'student_number' => $record->student?->student_number,
            'student_name' => $record->student ? trim($record->student->first_name.' '.$record->student->last_name) : '',
            'classroom' => $record->classroom ? trim($record->classroom->grade.' '.$record->classroom->section_name) : '',
            'category' => $record->category, 'summary' => $record->summary, 'details' => $record->details,
            'action_taken' => $record->action_taken, 'status' => $record->status, 'follow_up_on' => $record->follow_up_on?->format('Y-m-d'),
        ])->values();

        return response()->json(['title' => 'گزارش پرونده‌های انضباطی', 'columns' => $columns, 'rows' => $rows])->header('Cache-Control', 'no-store, private');
    }

    private function safeCsvRow(array $values): array
    {
        return array_map(function ($value) {
            $value = (string) ($value ?? '');
            $first = $value[0] ?? '';
            $direct = $first !== '' && (str_contains('=+-@', $first) || ord($first) < 0x20);
            $afterWhitespace = preg_match('/^[\\p{Z}\\s]*[=+\\-@]/u', $value) === 1;

            return $direct || $afterWhitespace ? "'".$value : $value;
        }, $values);
    }

    public function analytics(Request $request, AuditLogger $audit)
    {
        $this->authorizeManage($request);
        $filters = $request->validate([
            'from' => 'required|date_format:Y-m-d',
            'to' => 'required|date_format:Y-m-d|after_or_equal:from',
            'classroom_id' => 'sometimes|nullable|ulid',
        ]);
        $rangeDays = (new \DateTimeImmutable($filters['from']))->diff(new \DateTimeImmutable($filters['to']))->days;
        abort_if($rangeDays !== false && $rangeDays > 366, 422, 'بازهٔ گزارش حداکثر یک سال است.');
        $organization = $request->attributes->get('organization');
        if (! empty($filters['classroom_id'])) {
            Classroom::where('organization_id', $organization->id)->whereKey($filters['classroom_id'])->firstOrFail();
        }
        $base = DisciplinaryRecord::query()->where('organization_id', $organization->id)->whereNull('archived_at')
            ->whereBetween('incident_date', [$filters['from'], $filters['to']])
            ->whereHas('student', fn ($students) => $students->where('organization_id', $organization->id))
            ->when(! empty($filters['classroom_id']), fn ($query) => $query->where('classroom_id', $filters['classroom_id']));
        $summary = (clone $base)->selectRaw('COUNT(*) AS record_count')
            ->selectRaw('COUNT(DISTINCT student_id) AS student_count')
            ->selectRaw("SUM(CASE WHEN status = 'open' THEN 1 ELSE 0 END) AS open_count")
            ->selectRaw("SUM(CASE WHEN status = 'follow_up' THEN 1 ELSE 0 END) AS follow_up_count")
            ->selectRaw("SUM(CASE WHEN status = 'closed' THEN 1 ELSE 0 END) AS closed_count")
            ->first();
        $byCategory = (clone $base)->select('category')
            ->selectRaw('COUNT(*) AS record_count')
            ->selectRaw('COUNT(DISTINCT student_id) AS student_count')
            ->groupBy('category')->orderByDesc('record_count')->orderBy('category')->limit(100)->get();
        $byStatus = (clone $base)->select('status')->selectRaw('COUNT(*) AS record_count')->groupBy('status')->get();
        $overdue = (clone $base)->whereIn('status', ['open', 'follow_up'])->whereNotNull('follow_up_on')->whereDate('follow_up_on', '<', now()->toDateString())->count();
        $audit->record('discipline.analytics.viewed', $organization->id, null, [
            'from' => $filters['from'], 'to' => $filters['to'],
            'classroom_filter' => ! empty($filters['classroom_id']),
            'record_count' => (int) ($summary->record_count ?? 0),
        ]);

        return response()->json([
            'period' => ['from' => $filters['from'], 'to' => $filters['to']],
            'summary' => [
                'record_count' => (int) ($summary->record_count ?? 0),
                'student_count' => (int) ($summary->student_count ?? 0),
                'open_count' => (int) ($summary->open_count ?? 0),
                'follow_up_count' => (int) ($summary->follow_up_count ?? 0),
                'closed_count' => (int) ($summary->closed_count ?? 0),
                'overdue_count' => (int) $overdue,
            ],
            'by_category' => $byCategory,
            'by_status' => $byStatus,
        ])->header('Cache-Control', 'no-store, private');
    }

    public function submitAppeal(Request $request, string $recordId, StudentAccessScope $studentScope, AuditLogger $audit)
    {
        $membership = $request->attributes->get('membership');
        abort_unless(in_array($membership?->role_key, ['student', 'guardian'], true), 403, 'ثبت بازبینی فقط برای دانش‌آموز یا سرپرست مجاز است.');
        $organization = $request->attributes->get('organization');
        $policy = DisciplineVisibilityPolicy::where('organization_id', $organization->id)->first();
        $roleVisibility = $policy?->role_visibility ?? [];
        abort_if(($roleVisibility[$membership->role_key] ?? 'none') === 'none', 403, 'برای نقش شما پروندهٔ قابل بازبینی نمایش داده نشده است.');
        $data = $request->validate(['reason' => 'required|string|min:10|max:3000']);
        $organization = $request->attributes->get('organization');
        $record = DisciplinaryRecord::where('organization_id', $organization->id)->whereKey($recordId)->firstOrFail();
        $configuredCategories = $policy?->role_categories ?? [];
        $allowedCategories = $configuredCategories[$membership->role_key] ?? ['*'];
        abort_unless(in_array('*', $allowedCategories, true) || in_array($record->category, $allowedCategories, true), 404);
        abort_unless($studentScope->forActiveRole($organization->id, $request->user(), $membership)->whereKey($record->student_id)->exists(), 404);

        $appeal = DB::transaction(function () use ($organization, $request, $recordId, $data, $audit) {
            $record = DisciplinaryRecord::where('organization_id', $organization->id)->whereKey($recordId)->lockForUpdate()->firstOrFail();
            $membership = $request->attributes->get('membership');
            $currentPolicy = DisciplineVisibilityPolicy::where('organization_id', $organization->id)->lockForUpdate()->first();
            $currentVisibility = $currentPolicy?->role_visibility ?? [];
            abort_if(($currentVisibility[$membership?->role_key] ?? 'none') === 'none', 403, 'برای نقش شما پروندهٔ قابل بازبینی نمایش داده نشده است.');
            $currentCategories = $currentPolicy?->role_categories ?? [];
            $currentAllowedCategories = $currentCategories[$membership?->role_key] ?? ['*'];
            abort_unless(in_array('*', $currentAllowedCategories, true) || in_array($record->category, $currentAllowedCategories, true), 404);
            abort_unless(app(StudentAccessScope::class)->lockForActiveRole($organization->id, $request->user(), $membership, $record->student_id), 404);
            abort_if(DisciplinaryAppeal::where('organization_id', $organization->id)->where('record_id', $record->id)->where('appellant_id', $request->user()->id)->exists(), 409, 'برای این رخداد قبلاً درخواست بازبینی ثبت شده است.');
            $appeal = DisciplinaryAppeal::create([
                'id' => (string) Str::ulid(), 'organization_id' => $organization->id,
                'record_id' => $record->id, 'appellant_id' => $request->user()->id,
                'reason' => trim($data['reason']), 'status' => 'pending',
            ]);
            $audit->record('discipline.appeal.submitted', $organization->id, $appeal, ['record_id' => $record->id, 'status' => 'pending']);

            return $appeal;
        }, 3);

        return response()->json(['appeal' => $appeal], 201)->header('Cache-Control', 'no-store, private');
    }

    public function myAppeals(Request $request, StudentAccessScope $studentScope)
    {
        $membership = $request->attributes->get('membership');
        abort_unless(in_array($membership?->role_key, ['student', 'guardian'], true), 403, 'فهرست بازبینی‌ها فقط برای دانش‌آموز یا سرپرست در دسترس است.');
        $organization = $request->attributes->get('organization');
        $policy = DisciplineVisibilityPolicy::where('organization_id', $organization->id)->first();
        $configuredCategories = $policy?->role_categories ?? [];
        $allowedCategories = $configuredCategories[$membership->role_key] ?? ['*'];
        $students = $studentScope->forActiveRole($organization->id, $request->user(), $membership)->select('students.id');
        $appeals = DisciplinaryAppeal::where('organization_id', $organization->id)->where('appellant_id', $request->user()->id)
            ->whereHas('record', fn ($query) => $query->where('organization_id', $organization->id)->whereIn('student_id', $students))
            ->with(['record:id,organization_id,student_id,incident_date,category,status'])
            ->orderByDesc('created_at')->paginate(50);
        $appeals->getCollection()->transform(function (DisciplinaryAppeal $appeal) use ($allowedCategories) {
            if ($appeal->record && ! in_array('*', $allowedCategories, true) && ! in_array($appeal->record->category, $allowedCategories, true)) {
                $appeal->setRelation('record', null);
            }

            return $appeal;
        });

        return response()->json($appeals)->header('Cache-Control', 'no-store, private');
    }

    public function appealQueue(Request $request, AuditLogger $audit)
    {
        $this->authorizeManage($request);
        $filters = $request->validate(['status' => 'sometimes|in:pending,accepted,rejected,all', 'page' => 'sometimes|integer|min:1']);
        $organization = $request->attributes->get('organization');
        $query = DisciplinaryAppeal::where('organization_id', $organization->id)
            ->when(($filters['status'] ?? 'pending') !== 'all', fn ($builder) => $builder->where('status', $filters['status'] ?? 'pending'))
            ->with([
                'appellant:id,name',
                'record' => fn ($records) => $records->where('organization_id', $organization->id)->select('id', 'organization_id', 'student_id', 'classroom_id', 'incident_date', 'category', 'summary', 'details', 'action_taken', 'status'),
                'record.student' => fn ($students) => $students->where('organization_id', $organization->id)->select('id', 'organization_id', 'first_name', 'last_name', 'student_number'),
                'record.classroom' => fn ($classrooms) => $classrooms->where('organization_id', $organization->id)->select('id', 'organization_id', 'grade', 'section_name'),
                'resolver:id,name',
            ])->orderByDesc('created_at');
        $page = $query->paginate(50);
        $audit->record('discipline.appeals.viewed', $organization->id, null, ['status' => $filters['status'] ?? 'pending', 'appeal_count' => $page->count()]);

        return response()->json($page)->header('Cache-Control', 'no-store, private');
    }

    public function resolveAppeal(Request $request, string $appealId, AuditLogger $audit)
    {
        $this->authorizeManage($request);
        $data = $request->validate([
            'decision' => 'required|in:accepted,rejected',
            'resolution' => 'required|string|min:5|max:2000',
        ]);
        $organization = $request->attributes->get('organization');
        $appeal = DB::transaction(function () use ($organization, $request, $appealId, $data, $audit) {
            $appeal = DisciplinaryAppeal::where('organization_id', $organization->id)->whereKey($appealId)->lockForUpdate()->firstOrFail();
            abort_unless($appeal->status === 'pending', 409, 'این درخواست قبلاً تعیین تکلیف شده است.');
            $appeal->update([
                'status' => $data['decision'], 'resolution' => trim($data['resolution']),
                'resolved_by' => $request->user()->id, 'resolved_at' => now(),
            ]);
            $audit->record('discipline.appeal.resolved', $organization->id, $appeal, [
                'record_id' => $appeal->record_id, 'decision' => $appeal->status,
            ]);

            return $appeal->fresh()->load(['record:id,incident_date,category,summary,status', 'resolver:id,name']);
        }, 3);

        return response()->json(['appeal' => $appeal])->header('Cache-Control', 'no-store, private');
    }

    public function store(Request $request, AuditLogger $audit)
    {
        $this->authorizeManage($request);
        $data = $request->validate([
            'student_id' => 'required|ulid',
            'classroom_id' => 'sometimes|nullable|ulid',
            'incident_date' => 'required|date_format:Y-m-d',
            'category' => 'required|string|max:60',
            'summary' => 'required|string|max:180',
            'details' => 'required|string|max:5000',
            'action_taken' => 'sometimes|nullable|string|max:3000',
            'status' => 'sometimes|in:open,follow_up,closed',
            'follow_up_on' => 'sometimes|nullable|date_format:Y-m-d|after_or_equal:incident_date',
        ]);
        $organization = $request->attributes->get('organization');
        $student = Student::where('organization_id', $organization->id)->where('registration_status', 'active')->whereKey($data['student_id'])->firstOrFail();
        $classroomId = $data['classroom_id'] ?? null;
        if ($classroomId) {
            Classroom::where('organization_id', $organization->id)->whereKey($classroomId)->firstOrFail();
            abort_unless(StudentEnrollment::where('organization_id', $organization->id)->where('student_id', $student->id)->where('classroom_id', $classroomId)->exists(), 422, 'کلاس انتخاب‌شده در سوابق ثبت‌نام این دانش‌آموز نیست.');
        }
        $record = DB::transaction(function () use ($organization, $request, $data, $classroomId, $audit) {
            $record = DisciplinaryRecord::create($data + [
                'id' => (string) Str::ulid(), 'organization_id' => $organization->id,
                'classroom_id' => $classroomId, 'status' => $data['status'] ?? 'open',
                'created_by' => $request->user()->id, 'updated_by' => $request->user()->id,
            ]);
            $audit->record('discipline.record.created', $organization->id, $record, ['category' => $record->category, 'status' => $record->status]);

            return $record;
        }, 3);

        return response()->json(['record' => $this->present($record->load(['student' => fn ($q) => $q->where('organization_id', $organization->id), 'classroom' => fn ($q) => $q->where('organization_id', $organization->id)]), 'full', $this->defaultFields()['teacher'])], 201)->header('Cache-Control', 'no-store, private');
    }

    public function update(Request $request, string $recordId, AuditLogger $audit)
    {
        $this->authorizeManage($request);
        $organization = $request->attributes->get('organization');
        $data = $request->validate([
            'incident_date' => 'sometimes|required|date_format:Y-m-d',
            'category' => 'sometimes|required|string|max:60',
            'summary' => 'sometimes|required|string|max:180',
            'details' => 'sometimes|required|string|max:5000',
            'action_taken' => 'sometimes|nullable|string|max:3000',
            'status' => 'sometimes|required|in:open,follow_up,closed',
            'follow_up_on' => 'sometimes|nullable|date_format:Y-m-d',
        ]);
        abort_if($data === [], 422, 'حداقل یک فیلد برای تغییر لازم است.');
        $record = DB::transaction(function () use ($organization, $recordId, $data, $request, $audit) {
            $record = DisciplinaryRecord::where('organization_id', $organization->id)->whereKey($recordId)->lockForUpdate()->firstOrFail();
            abort_if($record->archived_at, 409, 'پروندهٔ بایگانی‌شده را نمی‌توان ویرایش کرد؛ ابتدا از بایگانی خارج کنید.');
            abort_if(($data['status'] ?? null) === 'archived', 422, 'برای بایگانی از عملیات مستقل بایگانی استفاده کنید.');
            $record->fill($data + ['updated_by' => $request->user()->id])->save();
            $audit->record('discipline.record.updated', $organization->id, $record, ['changed_fields' => array_keys($data), 'status' => $record->status]);

            return $record->fresh()->load(['student' => fn ($q) => $q->where('organization_id', $organization->id), 'classroom' => fn ($q) => $q->where('organization_id', $organization->id)]);
        }, 3);

        return response()->json(['record' => $this->present($record, 'full', $this->defaultFields()['teacher'])])->header('Cache-Control', 'no-store, private');
    }

    public function eraseSensitiveRecord(Request $request, string $recordId, AuditLogger $audit)
    {
        $organization = $request->attributes->get('organization');
        $membership = $request->attributes->get('membership');
        abort_unless($request->user()->is_platform_admin || in_array($membership?->role_key, ['organization_admin', 'school_manager'], true), 403, 'حذف دائمی پرونده فقط برای مدیر مدرسه/سازمان مجاز است.');
        abort_unless(config('privacy.manual_case_erasure_enabled'), 409, 'حذف پرونده تا تأیید رسمی مدرسه دربارهٔ نگهداری یا حذف سوابق وابسته غیرفعال است.');
        $data = $request->validate([
            'reason' => 'required|string|min:8|max:500',
            'confirmation' => 'required|in:DELETE',
        ]);

        $appealsDeleted = DB::transaction(function () use ($organization, $recordId, $data, $audit) {
            DB::table('organizations')->where('id', $organization->id)->lockForUpdate()->first();
            $record = DisciplinaryRecord::where('organization_id', $organization->id)->whereKey($recordId)->lockForUpdate()->firstOrFail();
            abort_if(DB::table('sensitive_retention_holds')->where('organization_id', $organization->id)->where('category', 'disciplinary')->where('record_id', $record->id)->whereNull('released_at')->exists(), 409, 'پرونده دارای legal hold فعال است و حذف نمی‌شود.');
            $appealsCount = $record->appeals()->count();
            $audit->record('discipline.record.manually_erased', $organization->id, $record, [
                'reason' => trim($data['reason']),
                'dependent_appeals_removed' => $appealsCount,
            ]);
            $record->delete();

            return $appealsCount;
        }, 3);

        return response()->json(['status' => 'sensitive_record_erased', 'dependent_appeals_removed' => $appealsDeleted])->header('Cache-Control', 'no-store, private');
    }

    public function archive(Request $request, string $recordId, AuditLogger $audit)
    {
        $this->authorizeManage($request);
        $data = $request->validate(['archive_reason' => 'required|string|min:8|max:2000']);
        $org = $request->attributes->get('organization');
        $record = DB::transaction(function () use ($org, $recordId, $request, $data, $audit) {
            $record = DisciplinaryRecord::where('organization_id', $org->id)->whereKey($recordId)->lockForUpdate()->firstOrFail();
            abort_if($record->archived_at, 409, 'پرونده از قبل بایگانی شده است.');
            $record->update(['archived_at' => now(), 'archived_by' => $request->user()->id, 'archive_reason' => trim($data['archive_reason']), 'updated_by' => $request->user()->id]);
            $audit->record('discipline.record.archived', $org->id, $record, ['record_status' => $record->status, 'archive_reason' => trim($data['archive_reason'])]);

            return $record->fresh();
        }, 3);

        return response()->json(['record' => $this->present($record, 'full', $this->defaultFields()['teacher'])])->header('Cache-Control', 'no-store, private');
    }

    public function restoreArchive(Request $request, string $recordId, AuditLogger $audit)
    {
        $this->authorizeManage($request);
        $data = $request->validate(['restore_reason' => 'required|string|min:8|max:2000']);
        $org = $request->attributes->get('organization');
        $record = DB::transaction(function () use ($org, $recordId, $request, $data, $audit) {
            $record = DisciplinaryRecord::where('organization_id', $org->id)->whereKey($recordId)->lockForUpdate()->firstOrFail();
            abort_unless($record->archived_at, 409, 'پرونده در بایگانی نیست.');
            $record->update(['archived_at' => null, 'archived_by' => null, 'archive_reason' => null, 'updated_by' => $request->user()->id]);
            $audit->record('discipline.record.restored_from_archive', $org->id, $record, ['restore_reason' => trim($data['restore_reason'])]);

            return $record->fresh();
        }, 3);

        return response()->json(['record' => $this->present($record, 'full', $this->defaultFields()['teacher'])])->header('Cache-Control', 'no-store, private');
    }

    private function present(DisciplinaryRecord $record, string $level, array $fields): array
    {
        $base = [
            'id' => $record->id,
            'incident_date' => $record->incident_date?->format('Y-m-d'),
            'category' => $record->category,
            'status' => $record->status,
            'visibility' => $level,
        ];
        if ($level !== 'full') {
            return $base;
        }
        $details = [];
        if ($fields['student_identity'] ?? false) {
            $details['student'] = $record->student ? ['id' => $record->student->id, 'name' => trim($record->student->first_name.' '.$record->student->last_name), 'student_number' => $record->student->student_number] : null;
        }
        if ($fields['classroom'] ?? false) {
            $details['classroom'] = $record->classroom ? trim($record->classroom->grade.' '.$record->classroom->section_name) : null;
        }
        if ($fields['summary'] ?? false) {
            $details['summary'] = $record->summary;
        }
        if ($fields['details'] ?? false) {
            $details['details'] = $record->details;
        }
        if ($fields['action_taken'] ?? false) {
            $details['action_taken'] = $record->action_taken;
        }
        if ($fields['follow_up_on'] ?? false) {
            $details['follow_up_on'] = $record->follow_up_on?->format('Y-m-d');
        }
        if ($fields['created_at'] ?? false) {
            $details['created_at'] = $record->created_at?->toIso8601String();
        }
        if ($record->archived_at && $level === 'full') {
            $details['archive'] = ['archived_at' => $record->archived_at->toIso8601String(), 'archive_reason' => $record->archive_reason];
        }

        return $base + $details;
    }

    private function authorizeManage(Request $request): void
    {
        $membership = $request->attributes->get('membership');
        abort_unless($this->isManager($request) || ($membership?->hasPermission('discipline.manage') ?? false), 403, 'مدیریت پروندهٔ انضباطی مجاز نیست.');
    }

    private function isManager(Request $request): bool
    {
        $membership = $request->attributes->get('membership');

        return $request->user()->is_platform_admin || in_array($membership?->role_key, ['organization_admin', 'school_manager'], true);
    }

    private function defaults(): array
    {
        return \App\Services\SchoolPolicyDefaults::for('discipline_visibility');
    }

    private function defaultFields(): array
    {
        return collect(self::ROLES)->mapWithKeys(fn ($role) => [$role => collect(self::FIELDS)->mapWithKeys(fn ($field) => [$field => true])->all()])->all();
    }

    private function defaultCategories(): array
    {
        return collect(self::ROLES)->mapWithKeys(fn ($role) => [$role => ['*']])->all();
    }
}
