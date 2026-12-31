<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\AttendanceStatusDefinition;
use App\Models\Organization;
use App\Services\AuditLogger;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class AttendanceStatusController extends Controller
{
    public function index(Request $request)
    {
        $organization = $request->attributes->get('organization');
        $membership = $request->attributes->get('membership');
        abort_unless($request->user()?->is_platform_admin
            || in_array($membership?->role_key, ['organization_admin', 'school_manager'], true)
            || ($membership?->hasPermission('attendance.view') ?? false)
            || ($membership?->hasPermission('attendance.manage') ?? false), 403, 'مشاهدهٔ طبقه‌بندی وضعیت‌های حضورغیاب مجاز نیست.');

        $date = $request->validate(['date' => 'sometimes|date_format:Y-m-d', 'status' => 'sometimes|in:active,retired,all']);
        $items = AttendanceStatusDefinition::where('organization_id', $organization->id)
            ->when(($date['status'] ?? 'active') !== 'all', fn ($query) => $query->where('status', $date['status'] ?? 'active'))
            ->when(! empty($date['date']), fn ($query) => $query->whereDate('effective_from', '<=', $date['date'])->where(fn ($q) => $q->whereNull('effective_until')->orWhereDate('effective_until', '>=', $date['date'])))
            ->orderBy('status')->orderBy('effective_from')->orderBy('label')->paginate(100);

        return response()->json($items)->header('Cache-Control', 'no-store, private');
    }

    public function store(Request $request, AuditLogger $audit)
    {
        $this->authorizeManage($request);
        $data = $request->validate([
            'code' => 'required|string|max:40|regex:/^custom_[a-z][a-z0-9_]*$/',
            'label' => 'required|string|min:1|max:80',
            'classification' => 'required|in:present,absent,late,excused,neutral',
            'counts_as_opportunity' => 'required|boolean',
            'effective_from' => 'required|date_format:Y-m-d',
            'effective_until' => 'sometimes|nullable|date_format:Y-m-d|after_or_equal:effective_from',
        ]);
        $data['counts_as_opportunity'] = filter_var($data['counts_as_opportunity'], FILTER_VALIDATE_BOOLEAN);
        $organization = $request->attributes->get('organization');
        $definition = DB::transaction(function () use ($organization, $request, $data, $audit) {
            Organization::whereKey($organization->id)->lockForUpdate()->firstOrFail();
            abort_if(AttendanceStatusDefinition::where('organization_id', $organization->id)->where('code', $data['code'])->exists(), 409, 'این کد قبلاً استفاده شده است؛ کدهای وضعیت تغییرناپذیرند و برای تغییر معنا باید کد تازه بسازید.');
            $definition = AttendanceStatusDefinition::create($data + [
                'id' => (string) Str::ulid(), 'organization_id' => $organization->id,
                'status' => 'active', 'created_by' => $request->user()->id,
            ]);
            $audit->record('attendance.status_definition.created', $organization->id, $definition, [
                'code' => $definition->code, 'classification' => $definition->classification,
                'counts_as_opportunity' => $definition->counts_as_opportunity,
                'effective_from' => $definition->effective_from->format('Y-m-d'),
                'effective_until' => $definition->effective_until?->format('Y-m-d'),
            ]);

            return $definition->fresh();
        }, 3);

        return response()->json(['status_definition' => $definition], 201)->header('Cache-Control', 'no-store, private');
    }

    public function retire(Request $request, string $definitionId, AuditLogger $audit)
    {
        $this->authorizeManage($request);
        $organization = $request->attributes->get('organization');
        $definition = DB::transaction(function () use ($organization, $request, $definitionId, $audit) {
            Organization::whereKey($organization->id)->lockForUpdate()->firstOrFail();
            $definition = AttendanceStatusDefinition::where('organization_id', $organization->id)->whereKey($definitionId)->lockForUpdate()->firstOrFail();
            abort_unless($definition->status === 'active', 409, 'این تعریف قبلاً بازنشسته شده است.');
            $definition->update(['status' => 'retired', 'retired_by' => $request->user()->id, 'retired_at' => now()]);
            $audit->record('attendance.status_definition.retired', $organization->id, $definition, [
                'code' => $definition->code, 'classification' => $definition->classification,
                'counts_as_opportunity' => $definition->counts_as_opportunity,
                'used_record_count' => DB::table('attendance_records')->where('organization_id', $organization->id)->where('status', $definition->code)->count(),
            ]);

            return $definition->fresh();
        }, 3);

        return response()->json(['status_definition' => $definition])->header('Cache-Control', 'no-store, private');
    }

    private function authorizeManage(Request $request): void
    {
        $membership = $request->attributes->get('membership');
        abort_unless($request->user()?->is_platform_admin
            || in_array($membership?->role_key, ['organization_admin', 'school_manager'], true)
            || ($membership?->hasPermission('attendance.manage') ?? false), 403, 'مدیریت وضعیت‌های سفارشی فقط برای مدیر یا دارندهٔ attendance.manage مجاز است.');
    }
}
