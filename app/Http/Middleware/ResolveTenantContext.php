<?php

namespace App\Http\Middleware;

use App\Models\Organization;
use App\Services\TenantDomainResolver;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class ResolveTenantContext
{
    public function __construct(private readonly TenantDomainResolver $domains) {}

    public function handle(Request $request, \Closure $next): Response
    {
        $domainOrganization = $this->domains->host($request);
        $headerOrganizationId = $request->header('X-Organization-ID');
        abort_if($domainOrganization && $headerOrganizationId && $headerOrganizationId !== $domainOrganization->id, 421, 'دامنهٔ این درخواست با سازمان انتخاب‌شده سازگار نیست.');
        $orgId = $headerOrganizationId ?: $domainOrganization?->id;
        abort_unless($orgId, 400, 'سازمان فعال در درخواست مشخص نشده است.');
        $org = Organization::query()->whereKey($orgId)->where('status', 'active')->first();
        abort_unless($org, 404, 'سازمان فعال یافت نشد.');
        $user = $request->user();
        abort_unless($user, 401);
        if (! $user->is_platform_admin) {
            $memberships = $user->memberships()->where('organization_id', $org->id)->where('role_key', '!=', 'platform_admin')->activeAt()->orderBy('role_key')->get();
            abort_unless($memberships->isNotEmpty(), 403, 'به این سازمان دسترسی ندارید.');
            $requestedRole = $request->header('X-Organization-Role');
            if ($memberships->count() > 1 && ! $requestedRole) {
                return response()->json(['code' => 'role_selection_required', 'message' => 'این حساب در سازمان چند نقش دارد؛ نقش فعال را انتخاب کنید.', 'roles' => $memberships->pluck('role_key')->values()], 409);
            }
            $membership = $requestedRole ? $memberships->firstWhere('role_key', $requestedRole) : $memberships->first();
            abort_unless($membership, 403, 'نقش انتخاب‌شده برای این سازمان معتبر نیست.');
            $request->attributes->set('membership', $membership);
        }
        $request->attributes->set('organization', $org);

        return $next($request);
    }
}
