<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Organization;
use App\Models\OrganizationMembership;
use App\Models\User;
use App\Services\AuditLogger;
use App\Services\IdentityHasher;
use App\Services\OrganizationRoleCatalog;
use App\Services\PermissionCatalog;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

class OrganizationMembershipController extends Controller
{
    public function permissionCatalog(Request $request)
    {
        $this->authorizeAdmin($request);
        $membership = $request->attributes->get('membership');
        $canGrantPrivileged = $request->user()->is_platform_admin || in_array($membership?->role_key, ['organization_admin', 'school_manager'], true);
        $permissions = array_map(fn ($item) => $item + ['assignable' => $canGrantPrivileged || ! in_array($item['key'], OrganizationRoleCatalog::ADMIN_ONLY_PERMISSIONS, true)], PermissionCatalog::options());

        return response()->json(['permissions' => $permissions])->header('Cache-Control', 'no-store, private');
    }

    public function index(Request $request)
    {
        $this->authorizeAdmin($request);
        $org = $request->attributes->get('organization');

        return OrganizationMembership::where('organization_id', $org->id)->with('user:id,name,email,phone,status')->paginate(50);
    }

    public function create(Request $request, IdentityHasher $hasher, AuditLogger $audit)
    {
        $this->authorizeAdmin($request);
        $org = $request->attributes->get('organization');
        $data = $request->validate(['user_id' => 'nullable|ulid', 'name' => 'required_without:user_id|string|max:200', 'national_id' => 'required_without:user_id|string|max:20', 'email' => 'nullable|email|max:255', 'phone' => 'nullable|string|max:30', 'role_key' => ['required', 'string', Rule::in(OrganizationRoleCatalog::KEYS)], 'permissions' => 'sometimes|array', 'scope' => 'sometimes|array']);
        $data['permissions'] = PermissionCatalog::normalize($data['permissions'] ?? []);
        $this->ensureGrantAllowed($request, $data['role_key'], $data['permissions']);
        abort_if(! empty($data['scope'] ?? []), 422, 'محدودسازی scope هنوز پشتیبانی نمی‌شود؛ scope باید خالی باشد.');
        $data['scope'] = [];
        [$membership,$temporaryPassword] = DB::transaction(function () use ($data, $hasher, $org, $audit) {
            $temporaryPassword = null;
            if (! empty($data['user_id'])) {
                $user = User::whereKey($data['user_id'])->lockForUpdate()->firstOrFail();
            } else {
                $hash = $hasher->hash($data['national_id']);
                $user = User::where('national_id_hash', $hash)->lockForUpdate()->first();
                if (! $user) {
                    $temporaryPassword = Str::random(24);
                    $user = User::create(['id' => (string) Str::ulid(), 'name' => $data['name'], 'national_id' => $hasher->normalize($data['national_id']), 'national_id_hash' => $hash, 'email' => $data['email'] ?? null, 'phone' => $data['phone'] ?? null, 'password' => $temporaryPassword, 'password_change_required' => true, 'status' => 'active']);
                }
            }
            abort_unless($user->status === 'active', 422, 'حساب غیرفعال را نمی‌توان به سازمان افزود.');
            abort_if($user->is_platform_admin, 422, 'حساب مدیر سامانه را نمی‌توان به‌عنوان عضو سازمان ثبت کرد.');
            $membership = OrganizationMembership::firstOrNew(['organization_id' => $org->id, 'user_id' => $user->id, 'role_key' => $data['role_key']]);
            if (! $membership->exists) {
                $membership->id = (string) Str::ulid();
            }$membership->fill(['permissions' => $data['permissions'], 'scope' => [], 'status' => 'active'])->save();
            $audit->record('organization.membership_created', $org->id, $membership, ['role_key' => $membership->role_key]);

            return [$membership->load('user:id,name,email,status'), $temporaryPassword];
        }, 3);

        return response()->json(['membership' => $membership, 'initial_password' => $temporaryPassword, 'message' => $temporaryPassword ? 'رمز موقت فقط همین بار نمایش داده می‌شود؛ کاربر باید در ورود نخست آن را عوض کند.' : null], 201);
    }

    public function update(Request $request, string $membershipId, AuditLogger $audit)
    {
        $this->authorizeAdmin($request);
        $org = $request->attributes->get('organization');
        $data = $request->validate(['role_key' => ['sometimes', 'string', Rule::in(OrganizationRoleCatalog::KEYS)], 'permissions' => 'sometimes|array', 'scope' => 'sometimes|array', 'status' => 'sometimes|in:active,suspended,revoked']);
        if (array_key_exists('permissions', $data)) {
            $data['permissions'] = PermissionCatalog::normalize($data['permissions']);
        }abort_if(! empty($data['scope'] ?? []), 422, 'محدودسازی scope هنوز پشتیبانی نمی‌شود؛ scope باید خالی باشد.');
        $data['scope'] = [];
        $updated = DB::transaction(function () use ($org, $membershipId, $data, $audit, $request) {
            Organization::whereKey($org->id)->lockForUpdate()->firstOrFail();
            $membership = OrganizationMembership::where('organization_id', $org->id)->whereKey($membershipId)->lockForUpdate()->firstOrFail();
            if (! $this->isFullAdmin($request)) {
                abort_unless(! in_array($membership->role_key, OrganizationRoleCatalog::PRIVILEGED_ROLES, true) && ! $membership->user?->is_platform_admin, 403, 'مدیر واگذارشده نمی‌تواند عضویت مدیر سامانه یا نقش مالی/مدیریتی را تغییر دهد.');
                $this->ensureGrantAllowed($request, $data['role_key'] ?? $membership->role_key, $data['permissions'] ?? $membership->permissions ?? []);
            }$privilegedRoles = ['organization_admin', 'school_manager'];
            $now = now();
            $wasPrivileged = in_array($membership->role_key, $privilegedRoles, true) && $membership->status === 'active' && (! $membership->starts_at || $membership->starts_at->lte($now)) && (! $membership->ends_at || $membership->ends_at->gte($now));
            $willBePrivileged = in_array($data['role_key'] ?? $membership->role_key, $privilegedRoles, true) && ($data['status'] ?? $membership->status) === 'active' && (! $membership->starts_at || $membership->starts_at->lte($now)) && (! $membership->ends_at || $membership->ends_at->gte($now));
            if ($wasPrivileged && ! $willBePrivileged) {
                $activeAdmins = OrganizationMembership::where('organization_id', $org->id)->whereIn('role_key', $privilegedRoles)->activeAt($now)->count();
                abort_if($activeAdmins <= 1, 409, 'آخرین مدیر فعال سازمان را نمی‌توان حذف یا تنزل‌داد.');
            }
            $membership->update($data);
            $audit->record('organization.membership_updated', $org->id, $membership, ['changed_fields' => array_keys($data)]);

            return $membership->fresh()->load('user:id,name,email,status');
        }, 3);

        return response()->json(['membership' => $updated]);
    }

    private function isFullAdmin(Request $request): bool
    {
        $membership = $request->attributes->get('membership');

        return $request->user()->is_platform_admin || in_array($membership?->role_key, ['organization_admin', 'school_manager'], true);
    }

    private function ensureGrantAllowed(Request $request, string $role, array $permissions): void
    {
        if ($this->isFullAdmin($request)) {
            return;
        }abort_if(in_array($role, OrganizationRoleCatalog::PRIVILEGED_ROLES, true), 403, 'مدیر واگذارشده اجازه‌ی اعطای نقش مدیریتی یا مالی را ندارد.');
        foreach (OrganizationRoleCatalog::ADMIN_ONLY_PERMISSIONS as $key) {
            abort_if(($permissions[$key] ?? false) === true, 403, 'مدیر واگذارشده اجازه‌ی اعطای مجوز حساس '.$key.' را ندارد.');
        }
    }

    private function authorizeAdmin(Request $request): void
    {
        $membership = $request->attributes->get('membership');
        abort_unless($this->isFullAdmin($request) || ($membership?->hasPermission('memberships.manage') ?? false), 403);
    }
}
