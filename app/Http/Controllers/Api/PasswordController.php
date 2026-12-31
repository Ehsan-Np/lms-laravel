<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\FamilyGuardian;
use App\Models\OtpChallenge;
use App\Models\PasswordResetAudit;
use App\Models\Student;
use App\Models\User;
use App\Services\AuditLogger;
use App\Services\IdentityHasher;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class PasswordController extends Controller
{
    public function change(Request $request, AuditLogger $audit)
    {
        $user = $request->user();
        $data = $request->validate(['password' => 'required|string|min:12|max:200|confirmed', 'current_password' => 'sometimes|required|string']);
        $currentTokenId = $user->currentAccessToken()?->getKey();
        DB::transaction(function () use ($user, $data, $currentTokenId, $request, $audit) {
            $locked = User::whereKey($user->id)->lockForUpdate()->firstOrFail();
            if (! $locked->password_change_required && (! isset($data['current_password']) || ! Hash::check($data['current_password'], $locked->password))) {
                throw ValidationException::withMessages(['current_password' => 'رمز فعلی درست نیست.']);
            }
            $locked->forceFill(['password' => $data['password'], 'password_change_required' => false])->save();
            $tokens = $locked->tokens();
            if ($currentTokenId) {
                $tokens->where('id', '!=', $currentTokenId)->delete();
            } else {
                $tokens->delete();
            }
            $audit->record('auth.password_changed', $request->attributes->get('organization')?->id, $locked);
        }, 3);

        return response()->json(['message' => 'رمز عبور با موفقیت تغییر کرد.']);
    }

    public function resetWithOtp(Request $request, IdentityHasher $hasher, AuditLogger $audit)
    {
        $data = $request->validate(['challenge_id' => 'required|ulid', 'national_id' => 'nullable|string|max:20', 'password' => 'required|string|min:12|max:200|confirmed']);
        $resetKey = 'otp-password-reset:'.$request->ip();
        abort_if(RateLimiter::tooManyAttempts($resetKey, (int) config('lms.otp.max_attempts')), 429, 'تعداد تلاش برای بازیابی بیش از حد مجاز است.');
        RateLimiter::hit($resetKey, 600);
        $userId = DB::transaction(function () use ($data, $hasher) {
            $challenge = OtpChallenge::whereKey($data['challenge_id'])->where('purpose', 'password_reset')->whereNotNull('verified_at')->where('expires_at', '>', now())->lockForUpdate()->firstOrFail();
            $query = User::where('phone', $challenge->phone)->where('status', 'active');
            if (! empty($data['national_id'])) {
                $query->where('national_id_hash', $hasher->hash($data['national_id']));
            }
            $matches = $query->lockForUpdate()->limit(2)->get();
            if ($matches->count() !== 1) {
                throw ValidationException::withMessages(['national_id' => 'اطلاعات حساب با شماره‌ی تأییدشده تطبیق داده نشد؛ اگر چند حساب دارید کد ملی همان حساب را وارد کنید.']);
            }
            $user = $matches->first();
            $user->forceFill(['password' => $data['password'], 'password_change_required' => false, 'phone_verified_at' => $user->phone_verified_at ?? now()])->save();
            $user->tokens()->delete();
            PasswordResetAudit::create(['id' => (string) Str::ulid(), 'organization_id' => null, 'target_user_id' => $user->id, 'actor_id' => null, 'actor_type' => 'otp_self_service', 'reason' => null, 'occurred_at' => now()]);
            $challenge->delete();

            return $user->id;
        }, 3);
        RateLimiter::clear($resetKey);
        $audit->record('auth.password_reset_otp', null, User::find($userId), ['actor_type' => 'otp_self_service']);

        return response()->json(['status' => 'password_reset', 'message' => 'رمز تغییر کرد و نشست‌های قبلی باطل شدند. اکنون با رمز جدید وارد شوید.']);
    }

    public function resetUser(Request $request, string $userId, AuditLogger $audit)
    {
        $org = $request->attributes->get('organization');
        $membership = $request->attributes->get('membership');
        abort_unless($request->user()->is_platform_admin || in_array($membership?->role_key, ['organization_admin', 'school_manager'], true) || ($membership?->hasPermission('users.password.reset') ?? false), 403);
        $data = $request->validate(['reason' => 'nullable|string|max:500']);
        $target = User::whereHas('memberships', fn ($q) => $q->where('organization_id', $org->id))->whereKey($userId)->firstOrFail();
        $temporary = Str::random(24);
        DB::transaction(function () use ($target, $temporary, $request, $org, $data) {
            $target = User::whereKey($target->id)->whereHas('memberships', fn ($q) => $q->where('organization_id', $org->id))->lockForUpdate()->firstOrFail();
            abort_if($target->is_platform_admin && ! $request->user()->is_platform_admin, 403, 'بازنشانی رمز مدیر سامانه از این مسیر مجاز نیست.');
            $target->forceFill(['password' => $temporary, 'password_change_required' => true])->save();
            $target->tokens()->delete();
            PasswordResetAudit::create(['id' => (string) Str::ulid(), 'organization_id' => $org->id, 'target_user_id' => $target->id, 'actor_id' => $request->user()->id, 'actor_type' => 'school_admin', 'reason' => $data['reason'] ?? null, 'occurred_at' => now()]);
        }, 3);
        $audit->record('user.password_reset', $org->id, $target, ['actor_type' => 'school_admin']);

        return response()->json(['temporary_password' => $temporary, 'must_change_on_login' => true, 'message' => 'این رمز فقط همین بار نمایش داده می‌شود؛ رمز قبلی یا رمز یک‌بارمصرف افشا نشده است.']);
    }

    public function resetStudent(Request $request, string $studentId, AuditLogger $audit)
    {
        $org = $request->attributes->get('organization');
        $actor = $request->user();
        $membership = $request->attributes->get('membership');
        $student = Student::where('organization_id', $org->id)->whereKey($studentId)->where('registration_status', 'active')->firstOrFail();
        $isAdmin = $actor->is_platform_admin || in_array($membership?->role_key, ['organization_admin', 'school_manager'], true) || ($membership?->hasPermission('students.password.reset') ?? false);
        $guardian = FamilyGuardian::where('family_id', $student->family_id)->where('user_id', $actor->id)->where('is_deceased', false)->where('can_reset_student_password', true)->whereHas('family', fn ($q) => $q->where('organization_id', $org->id)->where('registration_status', 'approved'))->first();
        abort_unless($isAdmin || $guardian, 403, 'شما مجاز به بازنشانی رمز دانش‌آموز نیستید.');
        abort_unless($student->user_id, 409, 'برای این دانش‌آموز حساب کاربری ایجاد نشده است.');
        $temporary = Str::random(24);
        DB::transaction(function () use ($student, $temporary, $actor, $org, $isAdmin, $request) {
            $lockedStudent = Student::where('organization_id', $org->id)->where('registration_status', 'active')->whereKey($student->id)->lockForUpdate()->firstOrFail();
            abort_unless($lockedStudent->user_id === $student->user_id, 409, 'حساب دانش‌آموز در این فاصله تغییر کرده است.');
            if (! $isAdmin) {
                $canReset = FamilyGuardian::where('family_id', $lockedStudent->family_id)->where('user_id', $actor->id)->where('can_reset_student_password', true)->where('is_deceased', false)->whereHas('family', fn ($q) => $q->where('organization_id', $org->id)->where('registration_status', 'approved'))->lockForUpdate()->first();
                abort_unless($canReset, 403, 'اجازه‌ی بازنشانی رمز این دانش‌آموز لغو شده است.');
            }
            $target = User::whereKey($lockedStudent->user_id)->lockForUpdate()->firstOrFail();
            abort_if($target->is_platform_admin && ! $actor->is_platform_admin, 403, 'بازنشانی رمز مدیر سامانه از این مسیر مجاز نیست.');
            $target->forceFill(['password' => $temporary, 'password_change_required' => true])->save();
            $target->tokens()->delete();
            PasswordResetAudit::create(['id' => (string) Str::ulid(), 'organization_id' => $org->id, 'target_user_id' => $target->id, 'actor_id' => $actor->id, 'actor_type' => $isAdmin ? 'school_admin' : 'guardian', 'reason' => $request->input('reason'), 'occurred_at' => now()]);
        }, 3);
        $audit->record('student.password_reset', $org->id, $student, ['actor_type' => $isAdmin ? 'school_admin' : 'guardian']);

        return response()->json(['temporary_password' => $temporary, 'must_change_on_login' => true, 'message' => 'این رمز فقط همین بار نمایش داده می‌شود. آن را امن به دانش‌آموز برسانید؛ رمز فعلی افشا یا بازیابی نشده است.']);
    }
}
