<?php

namespace App\Http\Middleware;

use App\Models\FamilyGuardian;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class RequireParentBotActivation
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();
        $org = $request->attributes->get('organization');
        if (! $user || ! $org || $user->is_platform_admin) {
            return $next($request);
        }
        $membership = $request->attributes->get('membership');
        if ($membership?->role_key === 'guardian') {
            $validGuardian = FamilyGuardian::where('user_id', $user->id)->where('is_deceased', false)->whereHas('family', fn ($q) => $q->where('organization_id', $org->id)->where(function ($status) use ($user) {
                $status->whereIn('registration_status', ['approved', 'changes_requested'])->orWhere(fn ($pending) => $pending->where('registration_status', 'pending')->where('created_by', $user->id));
            }))->exists();
            if (! $validGuardian) {
                $hasTenantGuardianLink = FamilyGuardian::where('user_id', $user->id)->whereHas('family', fn ($q) => $q->where('organization_id', $org->id))->exists();
                abort_unless($hasTenantGuardianLink, 404, 'پرونده‌ی خانوادگی در دسترس نیست.');
                abort(403, 'دسترسی سرپرستی این حساب در این سازمان فعال نیست.');
            }
        }
        $guardians = FamilyGuardian::where('user_id', $user->id)->where('is_deceased', false)->whereHas('family', fn ($q) => $q->where('organization_id', $org->id)->where('registration_status', 'approved'))->with('family.guardians.user')->get();
        foreach ($guardians as $guardian) {
            $family = $guardian->family;
            foreach ($family?->guardians ?? [] as $member) {
                if ($member->is_deceased || ! $member->user) {
                    continue;
                }
                if ($member->user->botConnections()->where('organization_id', $org->id)->where('status', 'active')->exists()) {
                    return $next($request);
                }
            }
        }
        if ($guardians->isNotEmpty()) {
            return response()->json(['code' => 'parent_bot_activation_required', 'message' => 'پیش از استفاده از پنل، دست‌کم یکی از سرپرستان فعال خانواده باید ربات مدرسه را متصل کند.', 'link_endpoint' => '/api/bots/link'], 428);
        }

        return $next($request);
    }
}
