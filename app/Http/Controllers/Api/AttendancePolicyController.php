<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\AttendanceRepeatedAbsencePolicy;
use App\Services\AuditLogger;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class AttendancePolicyController extends Controller
{
    public function show(Request $request)
    {
        $this->authorizeManage($request);
        $organization = $request->attributes->get('organization');
        $policy = AttendanceRepeatedAbsencePolicy::where('organization_id', $organization->id)->first();

        return response()->json(['policy' => $policy ? ($policy->toArray() + ['configured' => true]) : $this->defaults()])->header('Cache-Control', 'no-store, private');
    }

    public function save(Request $request, AuditLogger $audit)
    {
        $this->authorizeManage($request);
        $data = $request->validate([
            'enabled' => 'required|boolean',
            'lookback_days' => 'required|integer|min:1|max:365',
            'threshold' => 'required|integer|min:1|max:1000',
            'threshold_mode' => 'required|in:count,percentage',
            'percentage_threshold' => 'nullable|numeric|gt:0|lte:100',
            'escalation_rules' => 'sometimes|nullable|array|max:5',
            'escalation_rules.*.minimum_value' => 'required|numeric|gt:0|lte:1000',
            'escalation_rules.*.action' => 'required|in:report_only,notify_guardian,notify_school_manager,notify_both',
            'measurement_unit' => 'required|in:days,sessions',
            'scope_mode' => 'required|in:classroom,grade,student',
            'count_excused' => 'required|boolean',
            'count_late' => 'required|boolean',
            'late_weight' => 'required|numeric|min:0|max:1',
            'follow_up_action' => 'required|in:report_only,notify_guardian,notify_school_manager,notify_both',
            'cooldown_days' => 'required|integer|min:0|max:90',
        ]);
        if ($data['threshold_mode'] === 'percentage' && empty($data['percentage_threshold'])) {
            throw ValidationException::withMessages(['percentage_threshold' => 'برای سیاست درصدی، حدنصاب درصدی الزامی است.']);
        }
        $rules = $data['escalation_rules'] ?? [];
        $previousValue = $data['threshold_mode'] === 'percentage' ? (float) ($data['percentage_threshold'] ?? 0) : (float) $data['threshold'];
        foreach ($rules as $index => $rule) {
            $value = (float) $rule['minimum_value'];
            if ($value <= $previousValue || ($data['threshold_mode'] === 'percentage' && $value > 100)) {
                throw ValidationException::withMessages(["escalation_rules.{$index}.minimum_value" => 'سطوح تشدید باید صعودی، یکتا و در همان مقیاس آستانه باشند.']);
            }
            $previousValue = $value;
        }
        $data['escalation_rules'] = array_values($rules);
        $data['percentage_threshold'] = $data['threshold_mode'] === 'percentage' ? (float) $data['percentage_threshold'] : null;
        $organization = $request->attributes->get('organization');
        $policy = DB::transaction(function () use ($organization, $request, $data, $audit) {
            DB::table('organizations')->where('id', $organization->id)->lockForUpdate()->first();
            $policy = AttendanceRepeatedAbsencePolicy::where('organization_id', $organization->id)->lockForUpdate()->first();
            if (! $policy) {
                $policy = AttendanceRepeatedAbsencePolicy::create($data + [
                    'id' => (string) Str::ulid(),
                    'organization_id' => $organization->id,
                    'updated_by' => $request->user()->id,
                ]);
            } else {
                $policy->fill($data + ['updated_by' => $request->user()->id])->save();
            }
            $audit->record('attendance.repeated_absence_policy.updated', $organization->id, $policy, [
                'enabled' => $policy->enabled,
                'lookback_days' => $policy->lookback_days,
                'threshold' => $policy->threshold,
                'threshold_mode' => $policy->threshold_mode,
                'percentage_threshold' => $policy->percentage_threshold,
                'escalation_rules' => $policy->escalation_rules,
                'measurement_unit' => $policy->measurement_unit,
                'scope_mode' => $policy->scope_mode,
                'count_excused' => $policy->count_excused,
                'count_late' => $policy->count_late,
                'follow_up_action' => $policy->follow_up_action,
                'cooldown_days' => $policy->cooldown_days,
            ]);

            return $policy->fresh();
        }, 3);

        return response()->json(['policy' => $policy->toArray() + ['configured' => true]])->header('Cache-Control', 'no-store, private');
    }

    public function alerts(Request $request)
    {
        $this->authorizeView($request);
        $filters = $request->validate([
            'classroom_id' => 'sometimes|nullable|ulid',
            'per_page' => 'sometimes|integer|min:1|max:100',
            'page' => 'sometimes|integer|min:1',
        ]);
        $organization = $request->attributes->get('organization');
        $policy = AttendanceRepeatedAbsencePolicy::where('organization_id', $organization->id)->first();
        if (! $policy || ! $policy->enabled) {
            return response()->json(['policy_enabled' => false, 'data' => [], 'current_page' => 1, 'last_page' => 1, 'per_page' => $filters['per_page'] ?? 50, 'total' => 0])->header('Cache-Control', 'no-store, private');
        }
        $from = now()->subDays(max(0, $policy->lookback_days - 1))->toDateString();
        $to = now()->toDateString();
        $dimensions = match ($policy->scope_mode) {
            'grade' => ['academic_year' => 'c.academic_year', 'grade' => 'c.grade'],
            'student' => [],
            default => ['classroom_id' => 's.classroom_id'],
        };
        $makeSource = function (bool $daily) use ($organization, $filters, $from, $to, $dimensions, $policy) {
            $source = DB::table('attendance_records as ar')
                ->join('attendance_sessions as s', function ($join) use ($organization) {
                    $join->on('s.id', '=', 'ar.attendance_session_id')->where('s.organization_id', '=', $organization->id);
                })
                ->join('classrooms as c', function ($join) use ($organization) {
                    $join->on('c.id', '=', 's.classroom_id')->where('c.organization_id', '=', $organization->id)->where('c.status', '=', 'active');
                })
                ->leftJoin('attendance_status_definitions as asd', function ($join) use ($organization) {
                    $join->on('asd.code', '=', 'ar.status')->where('asd.organization_id', '=', $organization->id);
                })
                ->where('ar.organization_id', $organization->id)
                ->where('s.status', 'submitted')
                ->whereDate('s.attendance_date', '>=', $from)->whereDate('s.attendance_date', '<=', $to)
                ->when($policy->scope_mode === 'classroom' && ! empty($filters['classroom_id']), fn (Builder $query) => $query->where('s.classroom_id', $filters['classroom_id']))
                ->select('ar.student_id');
            foreach ($dimensions as $alias => $column) {
                $source->addSelect(DB::raw($column.' AS '.$alias));
            }
            if ($daily) {
                $source->selectRaw('DATE(s.attendance_date) AS attendance_day')
                    ->selectRaw("MAX(CASE WHEN COALESCE(asd.counts_as_opportunity, 1) = 1 AND COALESCE(asd.classification, ar.status) = 'absent' THEN 1 ELSE 0 END) AS absent_day")
                    ->selectRaw("MAX(CASE WHEN COALESCE(asd.counts_as_opportunity, 1) = 1 AND COALESCE(asd.classification, ar.status) = 'late' THEN 1 ELSE 0 END) AS late_day")
                    ->selectRaw("MAX(CASE WHEN COALESCE(asd.counts_as_opportunity, 1) = 1 AND COALESCE(asd.classification, ar.status) = 'excused' THEN 1 ELSE 0 END) AS excused_day")
                    ->selectRaw('MAX(CASE WHEN COALESCE(asd.counts_as_opportunity, 1) = 1 THEN 1 ELSE 0 END) AS opportunity_count')
                    ->groupBy(...array_merge(['ar.student_id'], array_values($dimensions), [DB::raw('DATE(s.attendance_date)')]));
            } else {
                $source->addSelect('s.attendance_date')
                    ->selectRaw("CASE WHEN COALESCE(asd.counts_as_opportunity, 1) = 1 AND COALESCE(asd.classification, ar.status) = 'absent' THEN 1 ELSE 0 END AS absent_day")
                    ->selectRaw("CASE WHEN COALESCE(asd.counts_as_opportunity, 1) = 1 AND COALESCE(asd.classification, ar.status) = 'late' THEN 1 ELSE 0 END AS late_day")
                    ->selectRaw("CASE WHEN COALESCE(asd.counts_as_opportunity, 1) = 1 AND COALESCE(asd.classification, ar.status) = 'excused' THEN 1 ELSE 0 END AS excused_day")
                    ->selectRaw('CASE WHEN COALESCE(asd.counts_as_opportunity, 1) = 1 THEN 1 ELSE 0 END AS opportunity_count');
            }

            return $source;
        };
        $source = $makeSource($policy->measurement_unit === 'days');
        $counts = DB::query()->fromSub($source, 'source')->select('student_id');
        foreach (array_keys($dimensions) as $alias) {
            $counts->addSelect($alias);
        }
        $counts->selectRaw('SUM(absent_day) AS absent_count')
            ->selectRaw('SUM(late_day) AS late_count')
            ->selectRaw('SUM(excused_day) AS excused_count')
            ->selectRaw('SUM(opportunity_count) AS opportunities')
            ->groupBy('student_id', ...array_keys($dimensions));
        $rowsQuery = DB::query()->fromSub($counts, 'counts')
            ->join('students as st', function ($join) use ($organization) {
                $join->on('st.id', '=', 'counts.student_id')->where('st.organization_id', '=', $organization->id)->where('st.registration_status', '=', 'active');
            })
            ->select('st.id as student_id', 'st.first_name', 'st.last_name', 'st.student_number')
            ->selectRaw('counts.absent_count, counts.late_count, counts.excused_count, counts.opportunities');
        if ($policy->scope_mode === 'classroom') {
            $rowsQuery->join('classrooms as c', function ($join) use ($organization) {
                $join->on('c.id', '=', 'counts.classroom_id')->where('c.organization_id', '=', $organization->id);
            })->addSelect('counts.classroom_id', 'c.grade', 'c.section_name')->selectRaw('NULL AS academic_year');
        } elseif ($policy->scope_mode === 'grade') {
            $rowsQuery->addSelect('counts.grade')->addSelect('counts.academic_year')->selectRaw('NULL AS classroom_id')->selectRaw('NULL AS section_name');
        } else {
            $rowsQuery->selectRaw('NULL AS classroom_id')->selectRaw('NULL AS grade')->selectRaw('NULL AS academic_year')->selectRaw('NULL AS section_name');
        }
        $rows = $rowsQuery->orderByDesc('counts.absent_count')->orderBy('st.last_name')->orderBy('st.first_name')->limit(5001)->get();
        $alerts = $rows->map(function ($row) use ($policy) {
            $late = $policy->count_late ? (float) $row->late_count * (float) $policy->late_weight : 0;
            $excused = $policy->count_excused ? (float) $row->excused_count : 0;
            $score = (float) $row->absent_count + $late + $excused;
            $rate = (int) $row->opportunities > 0 ? round(min($score, (float) $row->opportunities) / (int) $row->opportunities * 100, 2) : 0.0;
            $thresholdValue = $policy->threshold_mode === 'percentage' ? (float) $policy->percentage_threshold : (float) $policy->threshold;
            $metricValue = $policy->threshold_mode === 'percentage' ? $rate : $score;
            $action = $policy->follow_up_action;
            $level = 0;
            foreach (($policy->escalation_rules ?? []) as $index => $rule) {
                if ($metricValue >= (float) $rule['minimum_value']) {
                    $action = $rule['action'];
                    $level = $index + 1;
                }
            }
            $scopeLabel = match ($policy->scope_mode) {
                'grade' => 'پایه '.trim((string) $row->grade).' · '.trim((string) $row->academic_year),
                'student' => 'همهٔ کلاس‌ها',
                default => trim((string) $row->grade.' '.$row->section_name),
            };

            return [
                'student_id' => $row->student_id,
                'student_name' => trim($row->first_name.' '.$row->last_name),
                'student_number' => $row->student_number,
                'classroom_id' => $row->classroom_id,
                'classroom' => $scopeLabel,
                'scope_mode' => $policy->scope_mode,
                'absent_count' => (int) $row->absent_count,
                'late_count' => (int) $row->late_count,
                'excused_count' => (int) $row->excused_count,
                'opportunities' => (int) $row->opportunities,
                'weighted_total' => round($score, 2),
                'percentage_total' => $rate,
                'threshold_mode' => $policy->threshold_mode,
                'threshold' => $thresholdValue,
                'metric_value' => $metricValue,
                'escalation_level' => $level,
                'requires_follow_up' => $action !== 'report_only', 'follow_up_action' => $action,
            ];
        })->filter(fn (array $row) => $row['metric_value'] >= $row['threshold'])->take(5000)->values();
        $page = max(1, (int) ($filters['page'] ?? 1));
        $perPage = max(1, min(100, (int) ($filters['per_page'] ?? 50)));
        $total = $alerts->count();

        return response()->json([
            'policy_enabled' => true,
            'period' => ['from' => $from, 'to' => $to, 'lookback_days' => $policy->lookback_days, 'measurement_unit' => $policy->measurement_unit, 'scope_mode' => $policy->scope_mode],
            'policy' => ['threshold' => $policy->threshold, 'threshold_mode' => $policy->threshold_mode, 'percentage_threshold' => $policy->percentage_threshold, 'escalation_rules' => $policy->escalation_rules, 'count_late' => $policy->count_late, 'late_weight' => (float) $policy->late_weight, 'count_excused' => $policy->count_excused, 'follow_up_action' => $policy->follow_up_action, 'cooldown_days' => $policy->cooldown_days, 'scope_mode' => $policy->scope_mode],
            'data' => $alerts->forPage($page, $perPage)->values(),
            'current_page' => $page,
            'last_page' => max(1, (int) ceil($total / $perPage)),
            'per_page' => $perPage,
            'total' => $total,
            'truncated' => $rows->count() > 5000,
        ])->header('Cache-Control', 'no-store, private');
    }

    private function authorizeManage(Request $request): void
    {
        $membership = $request->attributes->get('membership');
        abort_unless($request->user()->is_platform_admin || in_array($membership?->role_key, ['organization_admin', 'school_manager'], true) || ($membership?->hasPermission('attendance.manage') ?? false), 403, 'مدیریت سیاست غیبت مکرر مجاز نیست.');
    }

    private function authorizeView(Request $request): void
    {
        $membership = $request->attributes->get('membership');
        abort_unless($request->user()->is_platform_admin || in_array($membership?->role_key, ['organization_admin', 'school_manager'], true) || ($membership?->hasPermission('attendance.view') ?? false) || ($membership?->hasPermission('attendance.manage') ?? false), 403, 'مشاهدهٔ هشدار غیبت مکرر مجاز نیست.');
    }

    private function defaults(): array
    {
        return \App\Services\SchoolPolicyDefaults::for('attendance_repeated_absence');
    }
}
