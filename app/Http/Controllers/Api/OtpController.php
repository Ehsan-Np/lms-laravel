<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\OtpChallenge;
use App\Models\Student;
use App\Models\User;
use App\Services\AuditLogger;
use App\Services\IdentityHasher;
use App\Services\Notifications\Sms\SmsGatewayFactory;
use App\Services\PhoneNumberNormalizer;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Throwable;

class OtpController extends Controller
{
    public function requestCode(Request $request, SmsGatewayFactory $gateways, PhoneNumberNormalizer $phones)
    {
        $data = $request->validate(['phone' => 'required|string|max:30', 'purpose' => 'required|in:login,password_reset,guardian_registration,guardian_claim']);
        $phone = $phones->normalizeIranianMobile($data['phone']);
        $key = 'otp:'.$phone.':'.$request->ip();
        abort_if(RateLimiter::tooManyAttempts($key, 5), 429, 'درخواست‌های بیش از حد؛ کمی بعد تلاش کنید.');
        abort_if(OtpChallenge::where('phone', $phone)->where('purpose', $data['purpose'])->where('created_at', '>', now()->subSeconds((int) config('lms.otp.resend_cooldown_seconds')))->exists(), 429, 'برای دریافت کد جدید کمی صبر کنید.');
        RateLimiter::hit($key, 60);
        $provider = config('lms.default_sms');
        $code = (string) random_int(100000, 999999);
        $challenge = OtpChallenge::create(['id' => (string) Str::ulid(), 'phone' => $phone, 'purpose' => $data['purpose'], 'code_hash' => hash_hmac('sha256', $code, (string) config('app.key')), 'attempts' => 0, 'expires_at' => now()->addSeconds(config('lms.otp.ttl_seconds')), 'provider' => $provider]);
        try {
            $gateways->make($provider)->sendOtp($phone, $code, []);
        } catch (Throwable $e) {
            logger()->warning('OTP SMS delivery failed', ['provider' => $provider, 'exception' => get_class($e)]);
            if (app()->environment('production')) {
                $challenge->delete();

                return response()->json(['message' => 'ارسال پیامک ممکن نشد؛ لطفاً بعداً تلاش کنید.'], 503);
            }
        }
        $response = ['challenge_id' => $challenge->id, 'expires_at' => $challenge->expires_at, 'resend_after_seconds' => config('lms.otp.resend_cooldown_seconds')];
        if (app()->environment('local')) {
            $response['debug_code'] = $code;
        }

        return response()->json($response, 201);
    }

    /** Request a one-time code for the authenticated account's proposed new phone. */
    public function requestPhoneChange(Request $request, SmsGatewayFactory $gateways, PhoneNumberNormalizer $phones)
    {
        $data = $request->validate(['new_phone' => 'required|string|max:30']);
        $phone = $phones->normalizeIranianMobile($data['new_phone']);
        $user = $request->user();
        abort_if(hash_equals((string) $user->phone, $phone), 422, 'شماره‌ی جدید با شماره‌ی فعلی یکسان است.');

        $rateKey = 'otp-phone-change-request:'.$user->id.':'.$request->ip();
        abort_if(RateLimiter::tooManyAttempts($rateKey, 5), 429, 'درخواست‌های بیش از حد؛ کمی بعد تلاش کنید.');
        $cooldown = (int) config('lms.otp.resend_cooldown_seconds');
        abort_if(OtpChallenge::where('user_id', $user->id)->where('purpose', 'phone_change')->where('created_at', '>', now()->subSeconds($cooldown))->exists(), 429, 'برای دریافت کد جدید کمی صبر کنید.');
        RateLimiter::hit($rateKey, 60);

        $provider = config('lms.default_sms');
        $code = (string) random_int(100000, 999999);
        $challenge = OtpChallenge::create([
            'id' => (string) Str::ulid(), 'user_id' => $user->id, 'phone' => $phone, 'purpose' => 'phone_change',
            'code_hash' => hash_hmac('sha256', $code, (string) config('app.key')), 'attempts' => 0,
            'expires_at' => now()->addSeconds(config('lms.otp.ttl_seconds')), 'provider' => $provider,
        ]);

        try {
            $gateways->make($provider)->sendOtp($phone, $code, []);
        } catch (Throwable $e) {
            logger()->warning('Phone change OTP delivery failed', ['exception' => get_class($e)]);
            if (app()->environment('production')) {
                $challenge->delete();

                return response()->json(['message' => 'ارسال پیامک ممکن نشد؛ لطفاً بعداً تلاش کنید.'], 503);
            }
        }

        $response = ['challenge_id' => $challenge->id, 'expires_at' => $challenge->expires_at, 'resend_after_seconds' => $cooldown];
        if (app()->environment('local')) {
            $response['debug_code'] = $code;
        }

        return response()->json($response, 201);
    }

    /** Verify the code and current password in one transaction, then rotate all sessions. */
    public function confirmPhoneChange(Request $request, AuditLogger $audit)
    {
        $data = $request->validate([
            'challenge_id' => 'required|ulid',
            'code' => 'required|string|size:6',
            'current_password' => 'required|string|max:200',
        ]);
        $user = $request->user();
        $rateKey = 'otp-phone-change-confirm:'.$user->id.':'.$request->ip();
        abort_if(RateLimiter::tooManyAttempts($rateKey, (int) config('lms.otp.max_attempts')), 429, 'تعداد تلاش برای تغییر شماره بیش از حد مجاز است.');
        RateLimiter::hit($rateKey, 600);

        $result = DB::transaction(function () use ($data, $user, $audit) {
            $challenge = OtpChallenge::whereKey($data['challenge_id'])
                ->where('user_id', $user->id)
                ->where('purpose', 'phone_change')
                ->where('expires_at', '>', now())
                ->lockForUpdate()->firstOrFail();
            $lockedUser = User::whereKey($user->id)->where('status', 'active')->lockForUpdate()->firstOrFail();
            if (! Hash::check($data['current_password'], $lockedUser->password)) {
                throw ValidationException::withMessages(['current_password' => 'رمز فعلی درست نیست.']);
            }
            abort_if($challenge->attempts >= config('lms.otp.max_attempts'), 429, 'تعداد تلاش ناموفق بیش از حد مجاز است.');
            $expected = hash_hmac('sha256', $data['code'], (string) config('app.key'));
            if (! hash_equals($challenge->code_hash, $expected)) {
                $challenge->increment('attempts');

                return false;
            }
            abort_if(hash_equals((string) $lockedUser->phone, (string) $challenge->phone), 409, 'شماره‌ی جدید با شماره‌ی فعلی یکسان است.');

            $lockedUser->forceFill(['phone' => $challenge->phone, 'phone_verified_at' => now()])->save();
            $lockedUser->tokens()->delete();
            $challenge->delete();
            $audit->record('auth.phone_changed', null, $lockedUser);

            return true;
        }, 3);

        if (! $result) {
            return response()->json(['message' => 'کد تأیید نادرست است.'], 422);
        }
        RateLimiter::clear($rateKey);

        return response()->json(['status' => 'phone_changed', 'message' => 'شماره‌ی جدید تأیید شد؛ برای اعمال امنیتی، دوباره وارد حساب شوید.']);
    }

    public function verify(Request $request)
    {
        $data = $request->validate(['challenge_id' => 'required|ulid', 'code' => 'required|string|size:6']);
        $challenge = DB::transaction(function () use ($data) {
            $challenge = OtpChallenge::whereKey($data['challenge_id'])->lockForUpdate()->firstOrFail();
            abort_if($challenge->verified_at || now()->greaterThanOrEqualTo($challenge->expires_at), 422, 'کد منقضی یا قبلاً مصرف شده است.');
            abort_if($challenge->attempts >= config('lms.otp.max_attempts'), 429, 'تعداد تلاش ناموفق بیش از حد مجاز است.');
            $expected = hash_hmac('sha256', $data['code'], (string) config('app.key'));
            if (! hash_equals($challenge->code_hash, $expected)) {
                $challenge->increment('attempts');

                return null;
            }
            $challenge->forceFill(['verified_at' => now()])->save();

            return $challenge->fresh();
        }, 3);
        if (! $challenge) {
            return response()->json(['message' => 'کد تأیید نادرست است.'], 422);
        }
        if ($challenge->purpose === 'login') {
            $users = User::where('phone', $challenge->phone)->where('status', 'active')->get();
            if ($users->isEmpty()) {
                return response()->json(['verified' => true, 'purpose' => 'login', 'account_found' => false], 404);
            }
            if ($users->count() > 1) {
                return response()->json(['verified' => true, 'account_selection_required' => true, 'challenge_id' => $challenge->id, 'message' => 'برای انتخاب حساب، شناسه‌ی ملی خود را وارد کنید.']);
            }

            return $this->issueToken($users->first(), $challenge);
        }

        return response()->json(['verified' => true, 'purpose' => $challenge->purpose, 'challenge_id' => $challenge->id]);
    }

    public function selectAccount(Request $request, IdentityHasher $hasher)
    {
        $data = $request->validate(['challenge_id' => 'required|ulid', 'national_id' => 'required|string|max:20']);
        $result = DB::transaction(function () use ($data, $hasher) {
            $challenge = OtpChallenge::whereKey($data['challenge_id'])->where('purpose', 'login')->whereNotNull('verified_at')->where('expires_at', '>', now())->lockForUpdate()->firstOrFail();
            $user = User::where('national_id_hash', $hasher->hash($data['national_id']))->where('phone', $challenge->phone)->where('status', 'active')->firstOrFail();

            return [$user, $challenge];
        }, 3);

        return $this->issueToken($result[0], $result[1]);
    }

    private function issueToken(User $user, OtpChallenge $challenge)
    {
        [$freshUser,$token] = DB::transaction(function () use ($user, $challenge) {
            $lockedChallenge = OtpChallenge::whereKey($challenge->id)->where('purpose', 'login')->whereNotNull('verified_at')->where('expires_at', '>', now())->lockForUpdate()->firstOrFail();
            abort_unless(hash_equals($lockedChallenge->phone, (string) $user->phone), 403, 'حساب با شماره‌ی تأییدشده مطابقت ندارد.');
            $freshUser = User::whereKey($user->id)->where('status', 'active')->lockForUpdate()->firstOrFail();
            $freshUser->forceFill(['phone_verified_at' => $freshUser->phone_verified_at ?? now()])->save();
            $plainToken = $freshUser->createToken('otp-session', ['*'], now()->addHours(12))->plainTextToken;
            $lockedChallenge->delete();

            return [$freshUser, $plainToken];
        }, 3);

        return response()->json(['verified' => true, 'access_token' => $token, 'token_type' => 'Bearer', 'user' => ['id' => $freshUser->id, 'name' => $freshUser->name, 'phone' => $freshUser->phone, 'password_change_required' => (bool) $freshUser->password_change_required], 'contexts' => $this->contexts($freshUser)]);
    }

    private function contexts(User $user)
    {
        $roles = $user->memberships()->where('role_key', '!=', 'platform_admin')->activeAt()->whereHas('organization', fn ($q) => $q->where('status', 'active'))->orderBy('role_key')->with('organization')->get()->map(fn ($m) => ['organization_id' => $m->organization_id, 'organization_name' => $m->organization?->name, 'role' => $m->role_key, 'permissions' => $m->permissions ?? []]);
        $studentContexts = Student::where('user_id', $user->id)->where('registration_status', 'active')->whereHas('organization', fn ($q) => $q->where('status', 'active'))->with('organization')->get()->map(fn ($s) => ['organization_id' => $s->organization_id, 'organization_name' => $s->organization?->name, 'role' => 'student', 'student_id' => $s->id]);

        return $roles->concat($studentContexts)->unique(fn ($c) => $c['organization_id'].'|'.$c['role'])->values();
    }
}
