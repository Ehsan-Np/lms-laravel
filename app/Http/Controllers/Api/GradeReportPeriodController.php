<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\GradeReportPeriod;
use App\Services\AuditLogger;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

class GradeReportPeriodController extends Controller
{
    public function index(Request $request)
    {
        $this->authorizeView($request);
        $filters = $request->validate([
            'academic_year' => 'sometimes|nullable|string|max:20',
            'status' => 'sometimes|in:active,archived,all',
            'page' => 'sometimes|integer|min:1',
        ]);
        $organization = $request->attributes->get('organization');
        $periods = GradeReportPeriod::where('organization_id', $organization->id)
            ->when(! empty($filters['academic_year']), fn ($query) => $query->where('academic_year', $filters['academic_year']))
            ->when(($filters['status'] ?? 'active') !== 'all', fn ($query) => $query->where('status', $filters['status'] ?? 'active'))
            ->orderByDesc('starts_on')->orderBy('name')->paginate(50);

        return response()->json($periods)->header('Cache-Control', 'no-store, private');
    }

    public function store(Request $request, AuditLogger $audit)
    {
        $this->authorizeManage($request);
        $data = $this->validatedData($request);
        $organization = $request->attributes->get('organization');
        $period = GradeReportPeriod::create($data + [
            'id' => (string) Str::ulid(),
            'organization_id' => $organization->id,
            'status' => 'active',
            'created_by' => $request->user()->id,
            'updated_by' => $request->user()->id,
        ]);
        $audit->record('grade_report_period.created', $organization->id, $period, [
            'academic_year' => $period->academic_year,
            'period_type' => $period->period_type,
            'starts_on' => $period->starts_on->toDateString(),
            'ends_on' => $period->ends_on->toDateString(),
        ]);

        return response()->json(['period' => $period], 201)->header('Cache-Control', 'no-store, private');
    }

    public function update(Request $request, string $periodId, AuditLogger $audit)
    {
        $this->authorizeManage($request);
        $organization = $request->attributes->get('organization');
        $period = GradeReportPeriod::where('organization_id', $organization->id)->whereKey($periodId)->firstOrFail();
        abort_if($period->status === 'archived', 409, 'بازهٔ بایگانی‌شده را نمی‌توان ویرایش کرد.');
        $data = $this->validatedData($request, $period);
        $period->fill($data + ['updated_by' => $request->user()->id])->save();
        $audit->record('grade_report_period.updated', $organization->id, $period, [
            'academic_year' => $period->academic_year,
            'period_type' => $period->period_type,
            'starts_on' => $period->starts_on->toDateString(),
            'ends_on' => $period->ends_on->toDateString(),
        ]);

        return response()->json(['period' => $period->fresh()])->header('Cache-Control', 'no-store, private');
    }

    public function archive(Request $request, string $periodId, AuditLogger $audit)
    {
        $this->authorizeManage($request);
        $organization = $request->attributes->get('organization');
        $period = GradeReportPeriod::where('organization_id', $organization->id)->whereKey($periodId)->firstOrFail();
        abort_if($period->status === 'archived', 409, 'این بازه قبلاً بایگانی شده است.');
        $period->update(['status' => 'archived', 'updated_by' => $request->user()->id]);
        $audit->record('grade_report_period.archived', $organization->id, $period, [
            'academic_year' => $period->academic_year,
            'period_type' => $period->period_type,
        ]);

        return response()->json(['period' => $period->fresh()])->header('Cache-Control', 'no-store, private');
    }

    private function validatedData(Request $request, ?GradeReportPeriod $period = null): array
    {
        $organizationId = $request->attributes->get('organization')->id;

        return $request->validate([
            'academic_year' => 'required|string|max:20',
            'name' => ['required', 'string', 'max:100', Rule::unique('grade_report_periods', 'name')
                ->where(fn ($query) => $query->where('organization_id', $organizationId)
                    ->where('academic_year', $request->input('academic_year')))
                ->ignore($period?->id)],
            'period_type' => 'required|in:regular,summer,makeup,custom',
            'starts_on' => 'required|date_format:Y-m-d',
            'ends_on' => 'required|date_format:Y-m-d|after_or_equal:starts_on',
            'regulation_profile' => 'sometimes|nullable|string|max:120',
            'regulation_version' => 'sometimes|nullable|string|max:80',
            'regulation_source' => 'sometimes|nullable|string|max:4000',
        ]);
    }

    private function authorizeView(Request $request): void
    {
        $membership = $request->attributes->get('membership');
        abort_unless(
            $request->user()->is_platform_admin
                || in_array($membership?->role_key, ['organization_admin', 'school_manager', 'teacher'], true)
                || ($membership?->hasPermission('grades.manage') ?? false),
            403,
            'مشاهدهٔ بازه‌های کارنامه مجاز نیست.'
        );
    }

    private function authorizeManage(Request $request): void
    {
        $membership = $request->attributes->get('membership');
        abort_unless(
            $request->user()->is_platform_admin
                || in_array($membership?->role_key, ['organization_admin', 'school_manager'], true)
                || ($membership?->hasPermission('grades.manage') ?? false),
            403,
            'مدیریت بازه‌های کارنامه مجاز نیست.'
        );
    }
}
