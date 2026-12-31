<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\OrganizationMembership;
use App\Models\Student;
use App\Models\TransportAssignment;
use App\Models\TransportRosterEvent;
use App\Models\TransportRoute;
use App\Models\TransportStop;
use App\Models\TransportVehicle;
use App\Models\User;
use App\Services\AuditLogger;
use App\Services\StudentAccessScope;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

class TransportController extends Controller
{
    public function routes(Request $request)
    {
        $organization = $request->attributes->get('organization');
        $membership = $request->attributes->get('membership');
        $query = TransportRoute::query()->where('organization_id', $organization->id)
            ->with(['stops' => fn ($stops) => $stops->where('organization_id', $organization->id)->where('status', 'active'), 'vehicle:id,organization_id,label,registration_number,capacity', 'driver:id,name'])
            ->withCount(['assignments as active_assignments_count' => fn (Builder $assignments) => $assignments
                ->where('organization_id', $organization->id)->where('status', 'active')->whereDate('starts_on', '<=', today())
                ->where(fn (Builder $query) => $query->whereNull('ends_on')->orWhereDate('ends_on', '>=', today()))]);
        if (! $this->canManage($request) && ! $membership?->hasPermission('transport.roster')) {
            abort_unless($membership?->role_key === 'teacher' || $membership?->role_key === 'staff', 403);
            $query->where('driver_user_id', $request->user()->id)->where('status', 'active');
        }
        $routes = $query->orderBy('route_name')->get();

        return response()->json(['data' => $routes->map(fn (TransportRoute $route) => $this->presentRoute($route))])
            ->header('Cache-Control', 'no-store, private');
    }

    public function vehicles(Request $request)
    {
        $organization = $request->attributes->get('organization');
        $this->authorizeManage($request);
        $vehicles = TransportVehicle::query()->where('organization_id', $organization->id)->where('status', 'active')->orderBy('label')->get();

        return response()->json(['data' => $vehicles->map(fn (TransportVehicle $vehicle) => $this->presentVehicle($vehicle))->values()])
            ->header('Cache-Control', 'no-store, private');
    }

    public function storeVehicle(Request $request, AuditLogger $audit)
    {
        $organization = $request->attributes->get('organization');
        $this->authorizeManage($request);
        $data = $request->validate([
            'label' => 'required|string|max:100',
            'registration_number' => ['required', 'string', 'max:32', Rule::unique('transport_vehicles', 'registration_number')->where(fn ($query) => $query->where('organization_id', $organization->id))],
            'capacity' => 'sometimes|nullable|integer|min:1|max:300',
        ]);
        $vehicle = DB::transaction(function () use ($request, $organization, $data, $audit): TransportVehicle {
            $this->lockManagerMembership($request, $organization->id);
            $vehicle = TransportVehicle::create($data + [
                'id' => (string) Str::ulid(),
                'organization_id' => $organization->id,
                'status' => 'active',
            ]);
            $audit->record('transport.vehicle_created', $organization->id, $vehicle, ['capacity' => $vehicle->capacity]);

            return $vehicle;
        }, 3);

        return response()->json(['vehicle' => $this->presentVehicle($vehicle)], 201)
            ->header('Cache-Control', 'no-store, private');
    }

    public function storeRoute(Request $request, AuditLogger $audit)
    {
        $organization = $request->attributes->get('organization');
        $this->authorizeManage($request);
        $data = $request->validate([
            'route_name' => 'required|string|max:120',
            'direction' => 'required|in:to_school,from_school',
            'vehicle_id' => 'sometimes|nullable|ulid',
            'driver_user_id' => 'sometimes|nullable|ulid',
            'stops' => 'required|array|min:1|max:30',
            'stops.*.stop_name' => 'required|string|max:120',
            'stops.*.sequence' => 'required|integer|min:1|max:30|distinct',
            'stops.*.planned_time' => 'sometimes|nullable|date_format:H:i',
        ]);
        $route = DB::transaction(function () use ($request, $organization, $data, $audit): TransportRoute {
            $this->lockManagerMembership($request, $organization->id);
            $this->assertVehicleAndDriver($organization->id, $data['vehicle_id'] ?? null, $data['driver_user_id'] ?? null);
            $route = TransportRoute::create([
                'id' => (string) Str::ulid(),
                'organization_id' => $organization->id,
                'route_name' => trim($data['route_name']),
                'direction' => $data['direction'],
                'vehicle_id' => $data['vehicle_id'] ?? null,
                'driver_user_id' => $data['driver_user_id'] ?? null,
                'status' => 'active',
            ]);
            foreach ($data['stops'] as $stop) {
                TransportStop::create([
                    'id' => (string) Str::ulid(),
                    'organization_id' => $organization->id,
                    'route_id' => $route->id,
                    'stop_name' => trim($stop['stop_name']),
                    'sequence' => $stop['sequence'],
                    'planned_time' => $stop['planned_time'] ?? null,
                    'status' => 'active',
                ]);
            }
            $audit->record('transport.route_created', $organization->id, $route, [
                'direction' => $route->direction,
                'stop_count' => count($data['stops']),
                'vehicle_assigned' => (bool) $route->vehicle_id,
                'driver_assigned' => (bool) $route->driver_user_id,
            ]);

            return $route->fresh()->load(['stops', 'vehicle', 'driver']);
        }, 3);

        return response()->json(['route' => $this->presentRoute($route)], 201)
            ->header('Cache-Control', 'no-store, private');
    }

    public function updateRoute(Request $request, string $route, AuditLogger $audit)
    {
        $organization = $request->attributes->get('organization');
        $this->authorizeManage($request);
        $data = $request->validate([
            'route_name' => 'sometimes|required|string|max:120',
            'direction' => 'sometimes|required|in:to_school,from_school',
            'vehicle_id' => 'sometimes|nullable|ulid',
            'driver_user_id' => 'sometimes|nullable|ulid',
            'status' => 'sometimes|in:active,archived',
        ]);
        $updated = DB::transaction(function () use ($request, $organization, $route, $data, $audit): TransportRoute {
            $this->lockManagerMembership($request, $organization->id);
            $record = TransportRoute::query()->where('organization_id', $organization->id)->whereKey($route)->lockForUpdate()->firstOrFail();
            $this->assertVehicleAndDriver(
                $organization->id,
                array_key_exists('vehicle_id', $data) ? $data['vehicle_id'] : $record->vehicle_id,
                array_key_exists('driver_user_id', $data) ? $data['driver_user_id'] : $record->driver_user_id,
            );
            if (array_key_exists('vehicle_id', $data) && $data['vehicle_id'] !== $record->vehicle_id) {
                abort_if($record->assignments()->where('organization_id', $organization->id)->where('status', 'active')->exists(), 409, 'پیش از تعویض وسیله، تخصیص‌های فعال مسیر را لغو کنید.');
            }
            if (($data['status'] ?? $record->status) === 'archived' && $record->status !== 'archived') {
                abort_if($record->assignments()->where('organization_id', $organization->id)->where('status', 'active')->exists(), 409, 'پیش از بایگانی مسیر، تخصیص‌های فعال دانش‌آموزان را لغو کنید.');
            }
            if (isset($data['route_name'])) {
                $data['route_name'] = trim($data['route_name']);
            }
            $record->fill($data)->save();
            $audit->record('transport.route_updated', $organization->id, $record, ['changed_fields' => array_keys($data)]);

            return $record->fresh()->load(['stops', 'vehicle', 'driver']);
        }, 3);

        return response()->json(['route' => $this->presentRoute($updated)])
            ->header('Cache-Control', 'no-store, private');
    }

    public function driverOptions(Request $request)
    {
        $filters = $request->validate(['q' => 'sometimes|nullable|string|max:120', 'page' => 'sometimes|integer|min:1']);
        $organization = $request->attributes->get('organization');
        $this->authorizeManage($request);
        $search = trim((string) ($filters['q'] ?? ''));
        $page = User::query()->where('status', 'active')
            ->whereHas('memberships', fn (Builder $memberships) => $memberships->where('organization_id', $organization->id)->whereIn('role_key', ['teacher', 'staff'])->activeAt())
            ->when($search !== '', fn (Builder $users) => $users->where('name', 'like', '%'.$search.'%'))
            ->orderBy('name')->paginate(50, ['id', 'name']);

        return response()->json($page)->header('Cache-Control', 'no-store, private');
    }

    public function studentOptions(Request $request)
    {
        $filters = $request->validate(['q' => 'sometimes|nullable|string|max:120', 'page' => 'sometimes|integer|min:1']);
        $organization = $request->attributes->get('organization');
        $this->authorizeManage($request);
        $search = trim((string) ($filters['q'] ?? ''));
        $page = Student::query()->where('organization_id', $organization->id)->where('registration_status', 'active')
            ->when($search !== '', fn (Builder $students) => $students->where(fn (Builder $match) => $match
                ->where('first_name', 'like', '%'.$search.'%')->orWhere('last_name', 'like', '%'.$search.'%')->orWhere('student_number', 'like', '%'.$search.'%')))
            ->orderBy('last_name')->orderBy('first_name')->paginate(50, ['id', 'first_name', 'last_name', 'student_number', 'grade']);
        $page->getCollection()->transform(fn (Student $student) => [
            'id' => $student->id,
            'name' => trim($student->first_name.' '.$student->last_name),
            'student_number' => $student->student_number,
            'grade' => $student->grade,
        ]);

        return response()->json($page)->header('Cache-Control', 'no-store, private');
    }

    public function assignStudent(Request $request, AuditLogger $audit)
    {
        $data = $request->validate([
            'route_id' => 'required|ulid',
            'stop_id' => 'required|ulid',
            'student_id' => 'required|ulid',
            'starts_on' => 'sometimes|nullable|date_format:Y-m-d',
            'ends_on' => 'sometimes|nullable|date_format:Y-m-d',
        ]);
        $organization = $request->attributes->get('organization');
        $this->authorizeManage($request);
        $data['starts_on'] = $data['starts_on'] ?? today()->toDateString();
        abort_if(! empty($data['ends_on']) && $data['ends_on'] < $data['starts_on'], 422, 'پایان تخصیص نمی‌تواند پیش از آغاز آن باشد.');
        $assignment = DB::transaction(function () use ($request, $organization, $data, $audit): TransportAssignment {
            $this->lockManagerMembership($request, $organization->id);
            $route = TransportRoute::query()->where('organization_id', $organization->id)->whereKey($data['route_id'])->lockForUpdate()->firstOrFail();
            abort_unless($route->status === 'active', 422, 'مسیر بایگانی‌شده قابل تخصیص نیست.');
            $stop = TransportStop::query()->where('organization_id', $organization->id)->where('route_id', $route->id)
                ->where('status', 'active')->whereKey($data['stop_id'])->firstOrFail();
            $student = Student::query()->where('organization_id', $organization->id)->whereKey($data['student_id'])
                ->where('registration_status', 'active')->lockForUpdate()->firstOrFail();
            $newEnd = $data['ends_on'] ?? '9999-12-31';
            $overlapQuery = TransportAssignment::query()->where('organization_id', $organization->id)->where('route_id', $route->id)
                ->where('status', 'active')->whereDate('starts_on', '<=', $newEnd)
                ->where(fn (Builder $query) => $query->whereNull('ends_on')->orWhereDate('ends_on', '>=', $data['starts_on']));
            abort_if((clone $overlapQuery)->where('student_id', $student->id)->exists(), 409, 'این دانش‌آموز از قبل برای این مسیر تخصیص فعال دارد.');
            $vehicle = $route->vehicle_id ? TransportVehicle::query()->where('organization_id', $organization->id)->whereKey($route->vehicle_id)->firstOrFail() : null;
            if ($vehicle?->capacity) {
                $intervals = TransportAssignment::query()->where('organization_id', $organization->id)->where('route_id', $route->id)->where('status', 'active')
                    ->get(['starts_on', 'ends_on'])->map(fn (TransportAssignment $item) => [
                        'start' => $item->starts_on->format('Y-m-d'),
                        'end' => $item->ends_on?->format('Y-m-d'),
                    ])->push(['start' => $data['starts_on'], 'end' => $data['ends_on'] ?? null]);
                $events = [];
                foreach ($intervals as $interval) {
                    $events[$interval['start']] = ($events[$interval['start']] ?? 0) + 1;
                    if ($interval['end']) {
                        $afterEnd = Carbon::parse($interval['end'])->addDay()->toDateString();
                        $events[$afterEnd] = ($events[$afterEnd] ?? 0) - 1;
                    }
                }
                ksort($events);
                $currentLoad = 0;
                $peakLoad = 0;
                foreach ($events as $change) {
                    $currentLoad += $change;
                    $peakLoad = max($peakLoad, $currentLoad);
                }
                abort_if($peakLoad > $vehicle->capacity, 422, 'ظرفیت وسیله برای بخشی از بازهٔ تخصیص تکمیل است.');
            }
            $assignment = TransportAssignment::create([
                'id' => (string) Str::ulid(),
                'organization_id' => $organization->id,
                'route_id' => $route->id,
                'stop_id' => $stop->id,
                'student_id' => $student->id,
                'starts_on' => $data['starts_on'],
                'ends_on' => $data['ends_on'] ?? null,
                'status' => 'active',
                'created_by' => $request->user()->id,
            ]);
            $audit->record('transport.student_assigned', $organization->id, $assignment, ['route_id' => $route->id, 'stop_id' => $stop->id]);

            return $assignment->fresh()->load(['route', 'stop', 'student']);
        }, 3);

        return response()->json(['assignment' => $this->presentAssignment($assignment)], 201)
            ->header('Cache-Control', 'no-store, private');
    }

    public function assignments(Request $request, string $route)
    {
        $filters = $request->validate(['status' => 'sometimes|in:active,inactive,all', 'page' => 'sometimes|integer|min:1']);
        $organization = $request->attributes->get('organization');
        $this->authorizeManage($request);
        $record = TransportRoute::query()->where('organization_id', $organization->id)->whereKey($route)->firstOrFail();
        $page = TransportAssignment::query()->where('organization_id', $organization->id)->where('route_id', $record->id)
            ->when(($filters['status'] ?? 'active') !== 'all', fn (Builder $assignments) => $assignments->where('status', $filters['status'] ?? 'active'))
            ->with(['route:id,organization_id,route_name,direction', 'stop:id,organization_id,route_id,stop_name,sequence,planned_time', 'student:id,organization_id,first_name,last_name,student_number,grade'])
            ->orderBy('status')->orderBy('starts_on')->paginate(100)
            ->through(fn (TransportAssignment $assignment) => $this->presentAssignment($assignment));

        return response()->json($page)->header('Cache-Control', 'no-store, private');
    }

    public function cancelAssignment(Request $request, string $assignment, AuditLogger $audit)
    {
        $organization = $request->attributes->get('organization');
        $this->authorizeManage($request);
        $cancelled = DB::transaction(function () use ($request, $organization, $assignment, $audit): TransportAssignment {
            $this->lockManagerMembership($request, $organization->id);
            $record = TransportAssignment::query()->where('organization_id', $organization->id)->whereKey($assignment)->lockForUpdate()->firstOrFail();
            abort_unless($record->status === 'active', 409, 'این تخصیص قبلاً لغو شده است.');
            $record->update(['status' => 'inactive']);
            $audit->record('transport.assignment_cancelled', $organization->id, $record, ['route_id' => $record->route_id]);

            return $record->fresh()->load(['route', 'stop', 'student']);
        }, 3);

        return response()->json(['assignment' => $this->presentAssignment($cancelled)])
            ->header('Cache-Control', 'no-store, private');
    }

    public function roster(Request $request)
    {
        $filters = $request->validate([
            'route_id' => 'required|ulid',
            'service_date' => 'required|date_format:Y-m-d|before_or_equal:today',
        ]);
        $organization = $request->attributes->get('organization');
        $route = TransportRoute::query()->where('organization_id', $organization->id)->where('status', 'active')->whereKey($filters['route_id'])->firstOrFail();
        $this->authorizeOperateRoute($request, $route);
        $assignments = TransportAssignment::query()->where('organization_id', $organization->id)->where('route_id', $route->id)->where('status', 'active')
            ->whereDate('starts_on', '<=', $filters['service_date'])
            ->where(fn (Builder $query) => $query->whereNull('ends_on')->orWhereDate('ends_on', '>=', $filters['service_date']))
            ->whereHas('student', fn (Builder $students) => $students->where('organization_id', $organization->id)->where('registration_status', 'active'))
            ->with([
                'stop:id,organization_id,route_id,stop_name,sequence,planned_time',
                'student:id,organization_id,first_name,last_name,student_number,grade',
                'rosterEvents' => fn ($events) => $events->where('organization_id', $organization->id)->whereDate('service_date', $filters['service_date']),
            ])->orderBy('stop_id')->get();

        return response()->json([
            'route' => ['id' => $route->id, 'route_name' => $route->route_name, 'direction' => $route->direction],
            'service_date' => $filters['service_date'],
            'data' => $assignments->map(fn (TransportAssignment $assignment) => [
                'id' => $assignment->id,
                'student' => $assignment->student ? ['id' => $assignment->student->id, 'name' => trim($assignment->student->first_name.' '.$assignment->student->last_name), 'student_number' => $assignment->student->student_number, 'grade' => $assignment->student->grade] : null,
                'stop' => $assignment->stop ? ['name' => $assignment->stop->stop_name, 'sequence' => $assignment->stop->sequence, 'planned_time' => $assignment->stop->planned_time] : null,
                'roster_status' => $assignment->rosterEvents->first()?->status,
                'recorded_at' => $assignment->rosterEvents->first()?->recorded_at?->toIso8601String(),
            ])->values(),
        ])->header('Cache-Control', 'no-store, private');
    }

    public function recordRoster(Request $request, string $assignment, AuditLogger $audit)
    {
        $data = $request->validate([
            'service_date' => 'required|date_format:Y-m-d|before_or_equal:today',
            'status' => 'required|in:boarded,dropped_off,not_present',
        ]);
        $organization = $request->attributes->get('organization');
        $event = DB::transaction(function () use ($request, $organization, $assignment, $data, $audit): TransportRosterEvent {
            $record = TransportAssignment::query()->where('organization_id', $organization->id)->whereKey($assignment)->lockForUpdate()->firstOrFail();
            $route = TransportRoute::query()->where('organization_id', $organization->id)->whereKey($record->route_id)->lockForUpdate()->firstOrFail();
            $this->lockActiveMembership($request, $organization->id);
            $this->authorizeOperateRoute($request, $route);
            abort_unless($route->status === 'active' && $record->status === 'active', 409, 'مسیر یا تخصیص دانش‌آموز فعال نیست.');
            abort_unless($record->starts_on->format('Y-m-d') <= $data['service_date'] && (! $record->ends_on || $record->ends_on->format('Y-m-d') >= $data['service_date']), 422, 'این دانش‌آموز در تاریخ انتخاب‌شده عضو فهرست مسیر نیست.');
            $studentIsActive = Student::query()->where('organization_id', $organization->id)->whereKey($record->student_id)->where('registration_status', 'active')->exists();
            abort_unless($studentIsActive, 409, 'پروندهٔ دانش‌آموز فعال نیست.');
            $event = TransportRosterEvent::query()->where('organization_id', $organization->id)->where('assignment_id', $record->id)
                ->whereDate('service_date', $data['service_date'])->lockForUpdate()->first();
            if ($event) {
                $event->update(['status' => $data['status'], 'recorded_at' => now(), 'recorded_by' => $request->user()->id]);
            } else {
                $event = TransportRosterEvent::create([
                    'id' => (string) Str::ulid(),
                    'organization_id' => $organization->id,
                    'assignment_id' => $record->id,
                    'service_date' => $data['service_date'],
                    'status' => $data['status'],
                    'recorded_at' => now(),
                    'recorded_by' => $request->user()->id,
                ]);
            }
            $audit->record('transport.roster_recorded', $organization->id, $event, ['status' => $event->status, 'service_date' => $data['service_date']]);

            return $event->fresh();
        }, 3);

        return response()->json(['event' => [
            'id' => $event->id,
            'assignment_id' => $event->assignment_id,
            'service_date' => $event->service_date?->format('Y-m-d'),
            'status' => $event->status,
            'recorded_at' => $event->recorded_at?->toIso8601String(),
        ]])->header('Cache-Control', 'no-store, private');
    }

    public function mine(Request $request, StudentAccessScope $studentScope)
    {
        $filters = $request->validate(['student_id' => 'sometimes|nullable|ulid', 'on' => 'sometimes|nullable|date_format:Y-m-d']);
        $organization = $request->attributes->get('organization');
        $membership = $request->attributes->get('membership');
        abort_unless(in_array($membership?->role_key, ['student', 'guardian'], true), 403);
        $on = $filters['on'] ?? today()->toDateString();
        $students = $studentScope->forActiveRole($organization->id, $request->user(), $membership)->where('registration_status', 'active');
        if (! empty($filters['student_id'])) {
            abort_unless($students->whereKey($filters['student_id'])->exists(), 403, 'این دانش‌آموز به حساب شما مرتبط نیست.');
            $students->whereKey($filters['student_id']);
        }
        $assignments = TransportAssignment::query()->where('organization_id', $organization->id)->whereIn('student_id', $students->pluck('id'))
            ->where('status', 'active')->whereDate('starts_on', '<=', $on)->where(fn (Builder $query) => $query->whereNull('ends_on')->orWhereDate('ends_on', '>=', $on))
            ->whereHas('route', fn (Builder $routes) => $routes->where('organization_id', $organization->id)->where('status', 'active'))
            ->with([
                'route:id,organization_id,route_name,direction,vehicle_id,driver_user_id,status',
                'stop:id,organization_id,route_id,stop_name,sequence,planned_time,status',
                'student:id,organization_id,first_name,last_name,student_number',
                'rosterEvents' => fn ($events) => $events->where('organization_id', $organization->id)->whereDate('service_date', $on),
            ])->get();

        return response()->json(['on' => $on, 'data' => $assignments->map(fn (TransportAssignment $assignment) => [
            'student' => $assignment->student ? ['id' => $assignment->student->id, 'name' => trim($assignment->student->first_name.' '.$assignment->student->last_name), 'student_number' => $assignment->student->student_number] : null,
            'route' => $assignment->route ? ['name' => $assignment->route->route_name, 'direction' => $assignment->route->direction === 'to_school' ? 'to_school' : 'from_school'] : null,
            'stop' => $assignment->stop ? ['name' => $assignment->stop->stop_name, 'sequence' => $assignment->stop->sequence, 'planned_time' => $assignment->stop->planned_time] : null,
            'status' => $assignment->rosterEvents->first()?->status,
        ])->values()])->header('Cache-Control', 'no-store, private');
    }

    private function canManage(Request $request): bool
    {
        $membership = $request->attributes->get('membership');

        return $request->user()->is_platform_admin || in_array($membership?->role_key, ['organization_admin', 'school_manager'], true)
            || $membership?->hasPermission('transport.manage');
    }

    private function authorizeManage(Request $request): void
    {
        abort_unless($this->canManage($request), 403, 'مدیریت مسیرهای حمل‌ونقل مجاز نیست.');
    }

    private function authorizeOperateRoute(Request $request, TransportRoute $route): void
    {
        if ($this->canManage($request)) {
            return;
        }
        $membership = $request->attributes->get('membership');
        if ($membership?->hasPermission('transport.roster')) {
            return;
        }
        $isAssignedDriver = $route->driver_user_id === $request->user()->id
            && in_array($membership?->role_key, ['teacher', 'staff'], true)
            && OrganizationMembership::query()->where('organization_id', $route->organization_id)->where('user_id', $request->user()->id)
                ->where('role_key', $membership->role_key)->activeAt()->exists();
        abort_unless($isAssignedDriver, 403, 'شما راننده یا مسئول فهرست این مسیر نیستید.');
    }

    private function lockManagerMembership(Request $request, string $organizationId): void
    {
        $membership = $request->attributes->get('membership');
        if (! $membership) {
            abort_unless($request->user()->is_platform_admin, 403);

            return;
        }
        $active = OrganizationMembership::query()->whereKey($membership->id)->where('organization_id', $organizationId)
            ->where('user_id', $request->user()->id)->where('role_key', $membership->role_key)->activeAt()->lockForUpdate()->first();
        abort_unless($active, 403, 'عضویت یا نقش فعال شما تغییر کرده است.');
        $request->attributes->set('membership', $active);
        $this->authorizeManage($request);
    }

    private function lockActiveMembership(Request $request, string $organizationId): void
    {
        $membership = $request->attributes->get('membership');
        if (! $membership) {
            abort_unless($request->user()->is_platform_admin, 403);

            return;
        }
        $active = OrganizationMembership::query()->whereKey($membership->id)->where('organization_id', $organizationId)
            ->where('user_id', $request->user()->id)->where('role_key', $membership->role_key)->activeAt()->lockForUpdate()->first();
        abort_unless($active, 403, 'عضویت یا نقش فعال شما تغییر کرده است.');
        $request->attributes->set('membership', $active);
    }

    private function assertVehicleAndDriver(string $organizationId, ?string $vehicleId, ?string $driverId): void
    {
        if ($vehicleId) {
            TransportVehicle::query()->where('organization_id', $organizationId)->where('status', 'active')->whereKey($vehicleId)->firstOrFail();
        }
        if ($driverId) {
            $valid = OrganizationMembership::query()->where('organization_id', $organizationId)->where('user_id', $driverId)
                ->whereIn('role_key', ['teacher', 'staff'])->activeAt()->whereHas('user', fn (Builder $users) => $users->where('status', 'active'))->exists();
            abort_unless($valid, 422, 'راننده باید حساب فعال معلم یا کارمند در همین مدرسه باشد.');
        }
    }

    private function presentVehicle(TransportVehicle $vehicle): array
    {
        return ['id' => $vehicle->id, 'label' => $vehicle->label, 'registration_number' => $vehicle->registration_number, 'capacity' => $vehicle->capacity, 'status' => $vehicle->status];
    }

    private function presentRoute(TransportRoute $route): array
    {
        return [
            'id' => $route->id,
            'route_name' => $route->route_name,
            'direction' => $route->direction,
            'status' => $route->status,
            'driver' => $route->driver ? ['id' => $route->driver->id, 'name' => $route->driver->name] : null,
            'vehicle' => $route->vehicle ? $this->presentVehicle($route->vehicle) : null,
            'active_assignments_count' => $route->active_assignments_count ?? null,
            'stops' => $route->relationLoaded('stops') ? $route->stops->map(fn (TransportStop $stop) => [
                'id' => $stop->id, 'stop_name' => $stop->stop_name, 'sequence' => $stop->sequence, 'planned_time' => $stop->planned_time, 'status' => $stop->status,
            ])->values() : [],
        ];
    }

    private function presentAssignment(TransportAssignment $assignment): array
    {
        return [
            'id' => $assignment->id,
            'status' => $assignment->status,
            'starts_on' => $assignment->starts_on?->format('Y-m-d'),
            'ends_on' => $assignment->ends_on?->format('Y-m-d'),
            'route' => $assignment->route ? ['id' => $assignment->route->id, 'route_name' => $assignment->route->route_name, 'direction' => $assignment->route->direction] : null,
            'stop' => $assignment->stop ? ['id' => $assignment->stop->id, 'stop_name' => $assignment->stop->stop_name, 'sequence' => $assignment->stop->sequence, 'planned_time' => $assignment->stop->planned_time] : null,
            'student' => $assignment->student ? ['id' => $assignment->student->id, 'name' => trim($assignment->student->first_name.' '.$assignment->student->last_name), 'student_number' => $assignment->student->student_number, 'grade' => $assignment->student->grade] : null,
        ];
    }
}
