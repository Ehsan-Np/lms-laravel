<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\NutritionMenu;
use App\Models\NutritionOrder;
use App\Services\AuditLogger;
use App\Services\StudentAccessScope;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class NutritionController extends Controller
{
    public function publicMenus(Request $request)
    {
        $this->authorizeFamilyMember($request);
        $organization = $request->attributes->get('organization');
        $menus = NutritionMenu::query()->where('organization_id', $organization->id)
            ->where('status', 'published')->where('service_at', '>', now())
            ->withCount(['orders as reserved_count' => fn ($orders) => $orders->where('status', 'reserved')])
            ->orderBy('service_at')->paginate(50);
        $menus->getCollection()->transform(fn (NutritionMenu $menu) => $this->presentMenu($menu));

        return response()->json($menus)->header('Cache-Control', 'no-store, private');
    }

    public function myStudents(Request $request, StudentAccessScope $scope)
    {
        $this->authorizeFamilyMember($request);
        $organization = $request->attributes->get('organization');
        $students = $scope->forActiveRole($organization->id, $request->user(), $request->attributes->get('membership'))
            ->orderBy('last_name')->orderBy('first_name')->get(['id', 'first_name', 'last_name', 'student_number']);

        return response()->json(['data' => $students->map(fn ($student) => [
            'id' => $student->id,
            'name' => trim($student->first_name.' '.$student->last_name),
            'student_number' => $student->student_number,
        ])])->header('Cache-Control', 'no-store, private');
    }

    public function myOrders(Request $request, StudentAccessScope $scope)
    {
        $this->authorizeFamilyMember($request);
        $organization = $request->attributes->get('organization');
        $studentIds = $scope->forActiveRole($organization->id, $request->user(), $request->attributes->get('membership'))->select('students.id');
        $orders = NutritionOrder::query()->where('organization_id', $organization->id)
            ->whereIn('student_id', $studentIds)
            ->with([
                'menu' => fn ($menus) => $menus->where('organization_id', $organization->id)->select('id', 'organization_id', 'title', 'service_at', 'order_closes_at', 'status'),
                'student' => fn ($students) => $students->where('organization_id', $organization->id)->select('id', 'organization_id', 'first_name', 'last_name', 'student_number'),
            ])->orderByDesc('created_at')->paginate(50);

        return response()->json($orders)->header('Cache-Control', 'no-store, private');
    }

    public function storeMenu(Request $request, AuditLogger $audit)
    {
        $this->authorizeManage($request);
        $data = $request->validate([
            'title' => 'required|string|max:180',
            'description' => 'sometimes|nullable|string|max:3000',
            'service_at' => 'required|date|after:now',
            'order_closes_at' => 'required|date|after:now|before:service_at',
            'capacity' => 'sometimes|nullable|integer|min:1|max:10000',
        ]);
        $organization = $request->attributes->get('organization');
        $menu = DB::transaction(function () use ($organization, $request, $data, $audit) {
            $menu = NutritionMenu::create([
                'id' => (string) Str::ulid(), 'organization_id' => $organization->id,
                'title' => trim($data['title']), 'description' => isset($data['description']) ? trim($data['description']) : null,
                'service_at' => $data['service_at'], 'order_closes_at' => $data['order_closes_at'],
                'capacity' => $data['capacity'] ?? null, 'status' => 'draft', 'created_by' => $request->user()->id,
            ]);
            $audit->record('nutrition.menu.created', $organization->id, $menu, ['status' => $menu->status, 'capacity_limited' => $menu->capacity !== null]);

            return $menu;
        }, 3);

        return response()->json(['menu' => $this->presentMenu($menu->loadCount(['orders as reserved_count' => fn ($orders) => $orders->where('status', 'reserved')]))], 201)
            ->header('Cache-Control', 'no-store, private');
    }

    public function updateMenu(Request $request, string $menuId, AuditLogger $audit)
    {
        $this->authorizeManage($request);
        $data = $request->validate([
            'title' => 'sometimes|required|string|max:180',
            'description' => 'sometimes|nullable|string|max:3000',
            'service_at' => 'sometimes|required|date|after:now',
            'order_closes_at' => 'sometimes|required|date|after:now',
            'capacity' => 'sometimes|nullable|integer|min:1|max:10000',
        ]);
        abort_if($data === [], 422, 'حداقل یک فیلد برای ویرایش پیش‌نویس لازم است.');
        $organization = $request->attributes->get('organization');
        $menu = DB::transaction(function () use ($organization, $menuId, $data, $audit) {
            $menu = NutritionMenu::where('organization_id', $organization->id)->whereKey($menuId)->lockForUpdate()->firstOrFail();
            abort_unless($menu->status === 'draft', 409, 'فقط پیش‌نویس منو قابل ویرایش است.');
            $serviceAt = isset($data['service_at']) ? Carbon::parse($data['service_at']) : $menu->service_at;
            $closesAt = isset($data['order_closes_at']) ? Carbon::parse($data['order_closes_at']) : $menu->order_closes_at;
            abort_if($serviceAt->lte(now()) || $closesAt->lte(now()) || $closesAt->gte($serviceAt), 422, 'پایان رزرو باید پس از اکنون و پیش از زمان سرو باشد.');
            foreach (['title', 'description'] as $field) {
                if (array_key_exists($field, $data) && is_string($data[$field])) {
                    $data[$field] = trim($data[$field]);
                }
            }
            $menu->fill($data)->save();
            $audit->record('nutrition.menu.updated', $organization->id, $menu, ['changed_fields' => array_keys($data)]);

            return $menu->fresh()->loadCount(['orders as reserved_count' => fn ($orders) => $orders->where('status', 'reserved')]);
        }, 3);

        return response()->json(['menu' => $this->presentMenu($menu)])->header('Cache-Control', 'no-store, private');
    }

    public function adminMenus(Request $request)
    {
        $this->authorizeManage($request);
        $filters = $request->validate([
            'status' => 'sometimes|in:draft,published,cancelled,all',
            'from' => 'sometimes|nullable|date', 'to' => 'sometimes|nullable|date|after_or_equal:from',
            'page' => 'sometimes|integer|min:1',
        ]);
        $organization = $request->attributes->get('organization');
        $menus = NutritionMenu::query()->where('organization_id', $organization->id)
            ->when(($filters['status'] ?? 'all') !== 'all', fn ($query) => $query->where('status', $filters['status']))
            ->when(! empty($filters['from']), fn ($query) => $query->where('service_at', '>=', $filters['from']))
            ->when(! empty($filters['to']), fn ($query) => $query->where('service_at', '<=', $filters['to']))
            ->withCount(['orders as reserved_count' => fn ($orders) => $orders->where('status', 'reserved')])
            ->orderByDesc('service_at')->paginate(50);
        $menus->getCollection()->transform(fn (NutritionMenu $menu) => $this->presentMenu($menu));

        return response()->json($menus)->header('Cache-Control', 'no-store, private');
    }

    public function updateMenuStatus(Request $request, string $menuId, AuditLogger $audit)
    {
        $this->authorizeManage($request);
        $data = $request->validate(['status' => 'required|in:published,cancelled']);
        $organization = $request->attributes->get('organization');
        $menu = DB::transaction(function () use ($organization, $menuId, $request, $data, $audit) {
            $menu = NutritionMenu::where('organization_id', $organization->id)->whereKey($menuId)->lockForUpdate()->firstOrFail();
            abort_if($menu->status === 'cancelled', 409, 'منوی لغوشده قابل فعال‌سازی مجدد نیست.');
            if ($data['status'] === 'published') {
                abort_unless($menu->status === 'draft', 409, 'این منو قبلاً منتشر شده است.');
                abort_if($menu->order_closes_at->lte(now()) || $menu->service_at->lte(now()), 422, 'مهلت سفارش یا زمان سرو منقضی شده است.');
            } elseif ($menu->status === 'draft') {
                abort_if($menu->service_at->lte(now()), 422, 'منوی پیش‌نویس پس از زمان سرو قابل لغو نیست.');
            }
            $cancelledOrders = 0;
            if ($data['status'] === 'cancelled') {
                $cancelledOrders = NutritionOrder::where('organization_id', $organization->id)
                    ->where('menu_id', $menu->id)->where('status', 'reserved')
                    ->update(['status' => 'cancelled', 'updated_by' => $request->user()->id, 'updated_at' => now()]);
            }
            $menu->update(['status' => $data['status']]);
            $audit->record('nutrition.menu.status_changed', $organization->id, $menu, [
                'status' => $menu->status, 'cancelled_orders_count' => $cancelledOrders,
            ]);

            return $menu->fresh()->loadCount(['orders as reserved_count' => fn ($orders) => $orders->where('status', 'reserved')]);
        }, 3);

        return response()->json(['menu' => $this->presentMenu($menu)])->header('Cache-Control', 'no-store, private');
    }

    public function storeOrder(Request $request, string $menuId, StudentAccessScope $scope, AuditLogger $audit)
    {
        $this->authorizeFamilyMember($request);
        $data = $request->validate(['student_id' => 'required|ulid']);
        $organization = $request->attributes->get('organization');
        $membership = $request->attributes->get('membership');
        $student = $scope->forActiveRole($organization->id, $request->user(), $membership)->whereKey($data['student_id'])->firstOrFail();
        $order = DB::transaction(function () use ($organization, $menuId, $student, $request, $scope, $membership, $audit) {
            $menu = NutritionMenu::where('organization_id', $organization->id)->whereKey($menuId)->lockForUpdate()->firstOrFail();
            abort_unless($menu->status === 'published', 409, 'این منو پذیرش رزرو ندارد.');
            abort_if($menu->order_closes_at->lte(now()) || $menu->service_at->lte(now()), 409, 'مهلت رزرو این وعده به پایان رسیده است.');
            abort_unless($scope->lockForActiveRole($organization->id, $request->user(), $membership, $student->id), 404);
            $order = NutritionOrder::where('organization_id', $organization->id)->where('menu_id', $menu->id)
                ->where('student_id', $student->id)->lockForUpdate()->first();
            abort_if($order && $order->status !== 'cancelled', 409, 'برای این دانش‌آموز قبلاً رزروی ثبت شده است.');
            $reserved = NutritionOrder::where('organization_id', $organization->id)->where('menu_id', $menu->id)->where('status', 'reserved')->count();
            abort_if($menu->capacity !== null && $reserved >= $menu->capacity, 409, 'ظرفیت این وعده تکمیل شده است.');
            if ($order) {
                $order->update(['status' => 'reserved', 'placed_by' => $request->user()->id, 'updated_by' => $request->user()->id]);
            } else {
                $order = NutritionOrder::create([
                    'id' => (string) Str::ulid(), 'organization_id' => $organization->id,
                    'menu_id' => $menu->id, 'student_id' => $student->id,
                    'placed_by' => $request->user()->id, 'status' => 'reserved',
                ]);
            }
            $audit->record('nutrition.order.reserved', $organization->id, $order, ['menu_id' => $menu->id, 'status' => 'reserved']);

            return $order->fresh()->load(['menu:id,organization_id,title,service_at,order_closes_at,status', 'student:id,organization_id,first_name,last_name,student_number']);
        }, 3);

        return response()->json(['order' => $this->presentOrder($order)], 201)->header('Cache-Control', 'no-store, private');
    }

    public function cancelMyOrder(Request $request, string $orderId, StudentAccessScope $scope, AuditLogger $audit)
    {
        $this->authorizeFamilyMember($request);
        $organization = $request->attributes->get('organization');
        $membership = $request->attributes->get('membership');
        $order = DB::transaction(function () use ($organization, $orderId, $request, $scope, $membership, $audit) {
            $order = NutritionOrder::where('organization_id', $organization->id)->whereKey($orderId)->lockForUpdate()->firstOrFail();
            abort_unless($scope->lockForActiveRole($organization->id, $request->user(), $membership, $order->student_id), 404);
            $menu = NutritionMenu::where('organization_id', $organization->id)->whereKey($order->menu_id)->lockForUpdate()->firstOrFail();
            abort_unless($order->status === 'reserved', 409, 'این رزرو دیگر قابل لغو نیست.');
            abort_if($menu->order_closes_at->lte(now()) || $menu->service_at->lte(now()), 409, 'لغو پس از پایان مهلت سفارش ممکن نیست.');
            $order->update(['status' => 'cancelled', 'updated_by' => $request->user()->id]);
            $audit->record('nutrition.order.cancelled', $organization->id, $order, ['menu_id' => $menu->id, 'status' => $order->status]);

            return $order->fresh()->load(['menu:id,organization_id,title,service_at,order_closes_at,status', 'student:id,organization_id,first_name,last_name,student_number']);
        }, 3);

        return response()->json(['order' => $this->presentOrder($order)])->header('Cache-Control', 'no-store, private');
    }

    public function orderQueue(Request $request, AuditLogger $audit)
    {
        $this->authorizeManage($request);
        $filters = $request->validate([
            'menu_id' => 'sometimes|nullable|ulid',
            'status' => 'sometimes|in:reserved,cancelled,served,not_collected,all',
            'page' => 'sometimes|integer|min:1',
        ]);
        $organization = $request->attributes->get('organization');
        $orders = NutritionOrder::query()->where('organization_id', $organization->id)
            ->when(! empty($filters['menu_id']), fn ($query) => $query->where('menu_id', $filters['menu_id']))
            ->when(($filters['status'] ?? 'reserved') !== 'all', fn ($query) => $query->where('status', $filters['status'] ?? 'reserved'))
            ->with([
                'menu' => fn ($menus) => $menus->where('organization_id', $organization->id)->select('id', 'organization_id', 'title', 'service_at', 'status'),
                'student' => fn ($students) => $students->where('organization_id', $organization->id)->select('id', 'organization_id', 'first_name', 'last_name', 'student_number'),
            ])->orderByDesc('created_at')->paginate(100);
        $audit->record('nutrition.orders.viewed', $organization->id, null, ['status' => $filters['status'] ?? 'reserved', 'order_count' => $orders->count()]);
        $orders->getCollection()->transform(fn (NutritionOrder $order) => $this->presentOrder($order));

        return response()->json($orders)->header('Cache-Control', 'no-store, private');
    }

    public function updateOrderStatus(Request $request, string $orderId, AuditLogger $audit)
    {
        $this->authorizeManage($request);
        $data = $request->validate(['status' => 'required|in:cancelled,served,not_collected']);
        $organization = $request->attributes->get('organization');
        $order = DB::transaction(function () use ($organization, $orderId, $request, $data, $audit) {
            $order = NutritionOrder::where('organization_id', $organization->id)->whereKey($orderId)->lockForUpdate()->firstOrFail();
            $menu = NutritionMenu::where('organization_id', $organization->id)->whereKey($order->menu_id)->lockForUpdate()->firstOrFail();
            abort_unless($order->status === 'reserved', 409, 'این رزرو قبلاً تعیین تکلیف شده است.');
            if (in_array($data['status'], ['served', 'not_collected'], true)) {
                abort_if($menu->service_at->gt(now()), 422, 'ثبت نتیجهٔ تحویل فقط پس از زمان سرو ممکن است.');
            }
            $order->update(['status' => $data['status'], 'updated_by' => $request->user()->id]);
            $audit->record('nutrition.order.status_changed', $organization->id, $order, ['menu_id' => $menu->id, 'status' => $order->status]);

            return $order->fresh()->load(['menu:id,organization_id,title,service_at,order_closes_at,status', 'student:id,organization_id,first_name,last_name,student_number']);
        }, 3);

        return response()->json(['order' => $this->presentOrder($order)])->header('Cache-Control', 'no-store, private');
    }

    private function presentMenu(NutritionMenu $menu): array
    {
        $reserved = (int) ($menu->reserved_count ?? 0);

        return [
            'id' => $menu->id, 'title' => $menu->title, 'description' => $menu->description,
            'service_at' => $menu->service_at?->toIso8601String(),
            'order_closes_at' => $menu->order_closes_at?->toIso8601String(),
            'capacity' => $menu->capacity, 'reserved_count' => $reserved,
            'available_capacity' => $menu->capacity === null ? null : max(0, $menu->capacity - $reserved),
            'status' => $menu->status,
        ];
    }

    private function presentOrder(NutritionOrder $order): array
    {
        return [
            'id' => $order->id, 'status' => $order->status,
            'created_at' => $order->created_at?->toIso8601String(),
            'student' => $order->student ? [
                'id' => $order->student->id, 'name' => trim($order->student->first_name.' '.$order->student->last_name),
                'student_number' => $order->student->student_number,
            ] : null,
            'menu' => $order->menu ? [
                'id' => $order->menu->id, 'title' => $order->menu->title,
                'service_at' => $order->menu->service_at?->toIso8601String(),
                'order_closes_at' => $order->menu->order_closes_at?->toIso8601String(), 'status' => $order->menu->status,
            ] : null,
        ];
    }

    private function authorizeFamilyMember(Request $request): void
    {
        abort_unless(in_array($request->attributes->get('membership')?->role_key, ['student', 'guardian'], true), 403, 'این عملیات فقط برای دانش‌آموز یا سرپرست مجاز است.');
    }

    private function authorizeManage(Request $request): void
    {
        $membership = $request->attributes->get('membership');
        $allowed = $request->user()->is_platform_admin
            || in_array($membership?->role_key, ['organization_admin', 'school_manager'], true)
            || ($membership?->hasPermission('nutrition.manage') ?? false);
        abort_unless($allowed, 403, 'مدیریت منوی تغذیه و رزروها مجاز نیست.');
    }
}
