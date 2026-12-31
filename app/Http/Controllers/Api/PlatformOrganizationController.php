<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Organization;
use App\Models\OrganizationMembership;
use App\Models\User;
use App\Services\AuditLogger;
use App\Services\TenantDomainResolver;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class PlatformOrganizationController extends Controller
{
    public function index(Request $request)
    {
        $this->ensurePlatformAdmin($request);
        $filters = $request->validate([
            'q' => ['nullable', 'string', 'max:120'],
            'status' => ['nullable', 'in:active,suspended,closed'],
        ]);

        $organizations = Organization::query()
            ->withCount(['memberships', 'students'])
            ->when(isset($filters['status']), fn (Builder $query) => $query->where('status', $filters['status']));

        $rawSearch = trim((string) ($filters['q'] ?? ''));
        $search = str_replace(['\\', '%', '_'], '', $rawSearch);
        if ($rawSearch !== '' && $search === '') {
            $organizations->whereRaw('1 = 0');
        } elseif ($search !== '') {
            $organizations->where(function (Builder $query) use ($search): void {
                $query->where('name', 'like', '%'.$search.'%')
                    ->orWhere('slug', 'like', '%'.$search.'%')
                    ->orWhere('domain', 'like', '%'.$search.'%');
            });
        }

        return $organizations->latest()->paginate(25)->appends($request->query());
    }

    /**
     * Return only the minimum account data needed to assign an initial tenant
     * administrator. National identifiers, phone numbers, credentials and
     * non-active accounts are never included in this picker response.
     */
    public function users(Request $request)
    {
        $this->ensurePlatformAdmin($request);
        $filters = $request->validate(['q' => ['nullable', 'string', 'max:120']]);

        $users = User::query()
            ->where('status', 'active')
            ->where('is_platform_admin', false)
            ->select(['id', 'name', 'email'])
            ->orderBy('name')
            ->orderBy('id');

        $rawSearch = trim((string) ($filters['q'] ?? ''));
        // Treat user-supplied SQL LIKE metacharacters as ordinary characters.
        $search = str_replace(['\\', '%', '_'], '', $rawSearch);
        if ($rawSearch !== '' && $search === '') {
            $users->whereRaw('1 = 0');
        } elseif ($search !== '') {
            $users->where(function (Builder $query) use ($search): void {
                $query->where('name', 'like', '%'.$search.'%')
                    ->orWhere('email', 'like', '%'.$search.'%');
            });
        }

        return $users->paginate(20)->appends($request->query());
    }

    public function create(Request $request, AuditLogger $audit, TenantDomainResolver $domains)
    {
        $this->ensurePlatformAdmin($request);
        $data = $request->validate([
            'name' => ['required', 'string', 'max:200'],
            'slug' => ['required', 'string', 'regex:/^[a-z0-9][a-z0-9-]{1,118}[a-z0-9]$/', 'unique:organizations,slug'],
            'type' => ['sometimes', 'in:school,training_center,other'],
            'domain' => ['nullable', 'string', 'max:253', 'unique:organizations,domain'],
            'admin_user_id' => ['required', 'ulid', 'exists:users,id'],
        ]);
        $data['domain'] = $this->normalizeDomain($data['domain'] ?? null, $domains);

        $organization = DB::transaction(function () use ($data, $audit): Organization {
            $admin = User::query()
                ->whereKey($data['admin_user_id'])
                ->where('status', 'active')
                ->lockForUpdate()
                ->firstOrFail();

            // Platform access is global and must not be represented as a tenant role.
            abort_if($admin->is_platform_admin, 422, 'حساب مدیر سامانه را نمی‌توان مدیر اولیه‌ی سازمان قرار داد.');

            $organization = Organization::query()->create([
                'id' => (string) Str::ulid(),
                'name' => $data['name'],
                'slug' => $data['slug'],
                'type' => $data['type'] ?? 'school',
                'domain' => $data['domain'] ?? null,
                'status' => 'active',
            ]);

            $membership = OrganizationMembership::query()->firstOrNew([
                'organization_id' => $organization->id,
                'user_id' => $admin->id,
                'role_key' => 'organization_admin',
            ]);
            if (! $membership->exists) {
                $membership->id = (string) Str::ulid();
            }
            $membership->fill(['status' => 'active', 'permissions' => []])->save();

            $audit->record('platform.organization_created', null, $organization, [
                'slug' => $organization->slug,
                'admin_user_id' => $admin->id,
            ]);

            return $organization;
        }, 3);

        return response()->json(['organization' => $organization], 201);
    }

    public function update(Request $request, string $organizationId, AuditLogger $audit, TenantDomainResolver $domains)
    {
        $this->ensurePlatformAdmin($request);
        $organization = Organization::query()->whereKey($organizationId)->firstOrFail();
        $data = $request->validate([
            'name' => ['sometimes', 'string', 'max:200'],
            'status' => ['sometimes', 'in:active,suspended,closed'],
            'domain' => ['sometimes', 'nullable', 'string', 'max:253', 'unique:organizations,domain,'.$organization->id],
            'branding' => ['sometimes', 'array'],
            'settings' => ['sometimes', 'array'],
        ]);
        if (array_key_exists('domain', $data)) {
            $data['domain'] = $this->normalizeDomain($data['domain'], $domains);
        }

        $updated = DB::transaction(function () use ($organizationId, $data, $request, $audit): Organization {
            $locked = Organization::query()->whereKey($organizationId)->lockForUpdate()->firstOrFail();
            if (isset($data['status']) && $locked->status === 'active' && $data['status'] !== 'active') {
                abort_if(
                    $request->header('X-Organization-ID') === $locked->id,
                    409,
                    'سازمان فعال در همین درخواست را نمی‌توان همزمان غیرفعال کرد.'
                );
            }

            $locked->update($data);
            $audit->record('platform.organization_updated', null, $locked, [
                'changed_fields' => array_keys($data),
            ]);

            return $locked->fresh();
        }, 3);

        return response()->json(['organization' => $updated]);
    }

    private function normalizeDomain(?string $domain, TenantDomainResolver $domains, ?string $exceptOrganizationId = null): ?string
    {
        if ($domain === null || trim($domain) === '') {
            return null;
        }

        $normalized = $domains->normalize($domain);
        if ($normalized === null) {
            throw ValidationException::withMessages(['domain' => 'دامنه معتبر نیست؛ فقط hostname بدون scheme، پورت یا مسیر پذیرفته می‌شود.']);
        }
        $duplicate = Organization::query()->whereRaw('LOWER(domain) = ?', [$normalized])
            ->when($exceptOrganizationId, fn ($query) => $query->where('id', '!=', $exceptOrganizationId))
            ->exists();
        if ($duplicate) {
            throw ValidationException::withMessages(['domain' => 'این دامنه قبلاً به سازمان دیگری تخصیص یافته است.']);
        }

        return $normalized;
    }

    private function ensurePlatformAdmin(Request $request): void
    {
        abort_unless($request->user()?->is_platform_admin, 403);
    }
}
