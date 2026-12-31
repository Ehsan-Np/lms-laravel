<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\FamilyGuardian;
use App\Models\Organization;
use App\Models\OrganizationMembership;
use App\Models\OtpChallenge;
use App\Models\Student;
use App\Models\User;
use App\Services\AuditLogger;
use App\Services\FeatureRegistry;
use App\Services\IdentityHasher;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class GuardianClaimController extends Controller
{
    public function claim(Request $request, IdentityHasher $hasher, AuditLogger $audit, FeatureRegistry $features)
    {
        $data = $request->validate(['challenge_id' => 'required|ulid', 'national_id' => 'required|string|max:20', 'name' => 'nullable|string|max:200']);
        $hash = $hasher->hash($data['national_id']);
        $candidateOrganizationIds = FamilyGuardian::query()->where('national_id_hash', $hash)->where('is_deceased', false)->whereNull('user_id')->with('family:id,organization_id')->get(['id', 'family_id'])->pluck('family.organization_id')->filter()->unique()->values()->all();
        abort_if($candidateOrganizationIds === [], 404, 'پرونده سرپرست با این اطلاعات یافت نشد.');
        [$user,$token,$linkedCount] = DB::transaction(function () use ($data, $hasher, $hash, $audit, $candidateOrganizationIds, $features) {
            $challenge = OtpChallenge::whereKey($data['challenge_id'])->where('purpose', 'guardian_claim')->whereNotNull('verified_at')->where('expires_at', '>', now())->lockForUpdate()->firstOrFail();
            $enabledOrganizationIds = Organization::query()->whereIn('id', $candidateOrganizationIds)->where('status', 'active')->lockForUpdate()->get()->filter(fn (Organization $organization) => $features->enabled('families', $organization))->modelKeys();
            abort_if($enabledOrganizationIds === [], 404, 'پرونده سرپرست با این اطلاعات یافت نشد.');
            $guardians = FamilyGuardian::where('national_id_hash', $hash)->where('is_deceased', false)->whereNull('user_id')->whereHas('family', fn ($query) => $query->whereIn('organization_id', $enabledOrganizationIds))->lockForUpdate()->get();
            abort_if($guardians->isEmpty(), 404, 'پرونده سرپرست با این اطلاعات یافت نشد.');
            foreach ($guardians as $guardian) {
                if ($guardian->phone && ! hash_equals($guardian->phone, $challenge->phone)) {
                    throw ValidationException::withMessages(['phone' => 'شماره‌ی تأییدشده با شماره‌ی اظهار‌شده در پرونده مطابقت ندارد.']);
                }
            }
            $user = User::where('national_id_hash', $hash)->lockForUpdate()->first();
            if ($user && $user->phone && $user->phone !== $challenge->phone) {
                throw ValidationException::withMessages(['national_id' => 'این شناسه قبلاً با شماره‌ی دیگری پیوند خورده است؛ با مدرسه تماس بگیرید.']);
            }
            if (! $user) {
                $user = User::create(['id' => (string) Str::ulid(), 'name' => $data['name'] ?? $guardians->first()->name, 'phone' => $challenge->phone, 'phone_verified_at' => $challenge->verified_at, 'national_id' => $hasher->normalize($data['national_id']), 'national_id_hash' => $hash, 'password' => Str::random(64), 'password_change_required' => true, 'status' => 'pending']);
            } else {
                $user->forceFill(['phone' => $challenge->phone, 'phone_verified_at' => $user->phone_verified_at ?? $challenge->verified_at])->save();
            }
            $orgIds = [];
            foreach ($guardians as $guardian) {
                $guardian->update(['user_id' => $user->id, 'verification_status' => 'otp_verified', 'verified_at' => $challenge->verified_at]);
                $family = $guardian->family()->first();
                if ($family && $family->registration_status === 'approved' && ! $guardian->is_deceased) {
                    $orgIds[] = $family->organization_id;
                    $membership = OrganizationMembership::firstOrNew(['organization_id' => $family->organization_id, 'user_id' => $user->id, 'role_key' => 'guardian']);
                    if (! $membership->exists) {
                        $membership->id = (string) Str::ulid();
                    }$membership->fill(['status' => 'active', 'permissions' => []])->save();
                }
            }
            if (count($orgIds)) {
                $user->forceFill(['status' => 'active'])->save();
            }$user = $user->fresh();
            $plainToken = $user->status === 'active' ? $user->createToken('guardian-otp-session', ['*'], now()->addHours(12))->plainTextToken : null;
            $challenge->delete();
            $audit->record('guardian.account_claimed', null, $user, ['linked_records' => $guardians->count()]);

            return [$user, $plainToken, $guardians->count()];
        }, 3);
        if ($user->status !== 'active') {
            return response()->json(['message' => 'اطلاعات با پرونده تطبیق دارد؛ حساب پس از تأیید مدرسه فعال می‌شود.', 'status' => 'pending_school_review'], 202);
        }

        return response()->json(['access_token' => $token, 'token_type' => 'Bearer', 'user' => ['id' => $user->id, 'name' => $user->name], 'contexts' => $this->contexts($user), 'message' => 'حساب سرپرست به سابقه‌ی خانوادگی خوداظهاری متصل شد.']);
    }

    private function contexts(User $user)
    {
        $roles = $user->memberships()->where('role_key', '!=', 'platform_admin')->activeAt()->whereHas('organization', fn ($q) => $q->where('status', 'active'))->orderBy('role_key')->with('organization')->get()->map(fn ($m) => ['organization_id' => $m->organization_id, 'organization_name' => $m->organization?->name, 'role' => $m->role_key, 'permissions' => $m->permissions ?? []]);
        $studentContexts = Student::where('user_id', $user->id)->where('registration_status', 'active')->whereHas('organization', fn ($q) => $q->where('status', 'active'))->with('organization')->get()->map(fn ($s) => ['organization_id' => $s->organization_id, 'organization_name' => $s->organization?->name, 'role' => 'student', 'student_id' => $s->id]);

        return $roles->concat($studentContexts)->unique(fn ($c) => $c['organization_id'].'|'.$c['role'])->values();
    }
}
