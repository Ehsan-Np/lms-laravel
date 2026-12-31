<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Organization;
use App\Models\Student;
use App\Models\User;
use App\Services\IdentityHasher;
use App\Services\TenantDomainResolver;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;

class AuthController extends Controller
{
    public function login(Request $request, IdentityHasher $hasher, TenantDomainResolver $domains)
    {
        $data = $request->validate(['identifier' => 'required|string|max:100', 'password' => 'required|string|max:200', 'organization_id' => 'nullable|ulid']);
        $domainOrganization = $domains->host($request);
        if ($domainOrganization) {
            abort_if(isset($data['organization_id']) && $data['organization_id'] !== $domainOrganization->id, 421, 'دامنهٔ این درخواست با سازمان انتخاب‌شده سازگار نیست.');
            $data['organization_id'] = $domainOrganization->id;
        }
        $identifier = $hasher->normalize($data['identifier']);
        $user = User::where('national_id_hash', $hasher->hash($identifier))->first();
        $matchedStudent = null;
        if (! $user && ! empty($data['organization_id'])) {
            $matchedStudent = Student::where('organization_id', $data['organization_id'])
                ->where('student_number', $identifier)
                ->where('registration_status', 'active')
                ->whereHas('organization', fn ($query) => $query->where('status', 'active'))
                ->with('account')
                ->first();
            $user = $matchedStudent?->account;
        }
        if (! $user) {
            $matches = Student::where('student_number', $identifier)
                ->when(isset($data['organization_id']), fn ($query) => $query->where('organization_id', $data['organization_id']))
                ->where('registration_status', 'active')
                ->whereHas('organization', fn ($query) => $query->where('status', 'active'))
                ->with(['account', 'organization'])
                ->get()
                ->filter(fn ($student) => $student->account?->isActive() && Hash::check($data['password'], $student->account->password))
                ->unique('user_id')
                ->values();
            if ($matches->count() === 1) {
                $matchedStudent = $matches->first();
                $user = $matchedStudent->account;
            } elseif ($matches->count() > 1) {
                $organizations = $matches->map(fn ($student) => ['id' => $student->organization_id, 'name' => $student->organization?->name])
                    ->unique('id')
                    ->values();

                return response()->json(['message' => 'شناسه در چند سازمان وجود دارد؛ سازمان را انتخاب کنید.', 'organizations' => $organizations], 409);
            }
        }
        if (! $user || ! $user->isActive() || ! Hash::check($data['password'], $user->password)) {
            return response()->json(['message' => 'شناسه یا رمز عبور نادرست است.'], 422);
        }
        $contexts = $this->contexts($user);
        if (! empty($data['organization_id'])) {
            $hasContext = $contexts->contains(fn ($c) => $c['organization_id'] === $data['organization_id']);
            $platformContext = $user->is_platform_admin && Organization::whereKey($data['organization_id'])->where('status', 'active')->exists();
            abort_unless($hasContext || $platformContext, 403, 'به این سازمان دسترسی ندارید.');
        }
        $token = $user->createToken('web-session', ['*'], now()->addHours(12))->plainTextToken;

        return response()->json(['access_token' => $token, 'token_type' => 'Bearer', 'user' => ['id' => $user->id, 'name' => $user->name, 'phone' => $user->phone, 'password_change_required' => (bool) $user->password_change_required], 'contexts' => $contexts, 'active_context' => $data['organization_id'] ?? null]);
    }

    public function me(Request $request)
    {
        return response()->json(['user' => ['id' => $request->user()->id, 'name' => $request->user()->name, 'phone' => $request->user()->phone, 'is_platform_admin' => $request->user()->is_platform_admin], 'contexts' => $this->contexts($request->user())]);
    }

    public function logout(Request $request)
    {
        $request->user()->currentAccessToken()?->delete();

        return response()->json(['message' => 'خروج انجام شد.']);
    }

    private function contexts(User $user)
    {
        $roles = $user->memberships()->where('role_key', '!=', 'platform_admin')->activeAt()->whereHas('organization', fn ($q) => $q->where('status', 'active'))->orderBy('role_key')->with('organization')->get()->map(fn ($m) => ['organization_id' => $m->organization_id, 'organization_name' => $m->organization?->name, 'role' => $m->role_key, 'permissions' => $m->permissions ?? []]);
        $studentContexts = $user->students()->where('registration_status', 'active')->whereHas('organization', fn ($q) => $q->where('status', 'active'))->with('organization')->get()->map(fn ($s) => ['organization_id' => $s->organization_id, 'organization_name' => $s->organization?->name, 'role' => 'student', 'student_id' => $s->id]);

        return $roles->concat($studentContexts)->unique(fn ($c) => $c['organization_id'].'|'.$c['role'])->values();
    }
}
