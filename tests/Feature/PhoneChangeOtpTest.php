<?php

namespace Tests\Feature;

use App\Models\OtpChallenge;
use App\Models\User;
use App\Services\Notifications\Sms\SmsGateway;
use App\Services\Notifications\Sms\SmsGatewayFactory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Mockery;
use Tests\TestCase;

class PhoneChangeOtpTest extends TestCase
{
    use RefreshDatabase;

    private function user(string $phone = '09120000001'): User
    {
        return User::create([
            'id' => (string) Str::ulid(), 'name' => 'Account owner', 'phone' => $phone,
            'phone_verified_at' => now()->subYear(), 'password' => 'old-account-password',
            'status' => 'active', 'password_change_required' => false,
        ]);
    }

    private function mockSms(string &$sentCode): void
    {
        config(['lms.default_sms' => 'kavenegar']);
        $gateway = Mockery::mock(SmsGateway::class);
        $gateway->shouldReceive('sendOtp')->once()->with('09123456789', Mockery::on(function ($code) use (&$sentCode) {
            $sentCode = (string) $code;

            return preg_match('/^\d{6}$/', $sentCode) === 1;
        }), [])->andReturn([]);
        $factory = Mockery::mock(SmsGatewayFactory::class);
        $factory->shouldReceive('make')->once()->with('kavenegar')->andReturn($gateway);
        $this->instance(SmsGatewayFactory::class, $factory);
    }

    public function test_phone_change_requires_authenticated_account_and_returns_no_phone_data_to_anonymous_user(): void
    {
        $this->postJson('/api/auth/phone/change/request', ['new_phone' => '09123456789'])->assertUnauthorized();
        $user = $this->user();
        $this->actingAs($user)->postJson('/api/auth/phone/change/request', ['new_phone' => 'invalid'])->assertUnprocessable();
        $this->assertDatabaseCount('otp_challenges', 0);
    }

    public function test_phone_change_uses_normalized_otp_and_current_password_then_revokes_all_sessions(): void
    {
        $user = $this->user();
        $user->createToken('old-browser');
        $user->createToken('old-mobile');
        $sentCode = '';
        $this->mockSms($sentCode);

        $request = $this->actingAs($user)->postJson('/api/auth/phone/change/request', ['new_phone' => '+۹۸ ۹۱۲ ۳۴۵ ۶۷۸۹'])
            ->assertCreated()->assertJsonStructure(['challenge_id', 'expires_at', 'resend_after_seconds']);
        $challengeId = $request->json('challenge_id');
        $challenge = OtpChallenge::findOrFail($challengeId);
        $this->assertSame('09123456789', $challenge->phone);
        $this->assertSame($user->id, $challenge->user_id);
        $this->assertSame('phone_change', $challenge->purpose);
        $this->assertStringNotContainsString($sentCode, $request->getContent());
        $this->assertSame(2, $user->tokens()->count());

        $this->actingAs($user)->postJson('/api/auth/phone/change/confirm', [
            'challenge_id' => $challengeId, 'code' => '000000', 'current_password' => 'old-account-password',
        ])->assertUnprocessable();
        $this->assertSame(1, $challenge->fresh()->attempts);
        $this->assertSame('09120000001', $user->fresh()->phone);
        $this->assertSame(2, $user->tokens()->count());

        $this->actingAs($user)->postJson('/api/auth/phone/change/confirm', [
            'challenge_id' => $challengeId, 'code' => $sentCode, 'current_password' => 'old-account-password',
        ])->assertOk()->assertJsonPath('status', 'phone_changed');
        $this->assertSame('09123456789', $user->fresh()->phone);
        $this->assertNotNull($user->fresh()->phone_verified_at);
        $this->assertSame(0, $user->tokens()->count());
        $this->assertDatabaseMissing('otp_challenges', ['id' => $challengeId]);
        $this->assertDatabaseHas('audit_events', ['event_key' => 'auth.phone_changed', 'subject_id' => $user->id]);
    }

    public function test_current_password_is_required_and_wrong_password_does_not_consume_the_challenge(): void
    {
        $user = $this->user();
        $challenge = OtpChallenge::create([
            'id' => (string) Str::ulid(), 'user_id' => $user->id, 'phone' => '09123456789', 'purpose' => 'phone_change',
            'code_hash' => hash_hmac('sha256', '654321', (string) config('app.key')), 'attempts' => 0, 'expires_at' => now()->addMinutes(5),
        ]);
        $this->actingAs($user)->postJson('/api/auth/phone/change/confirm', [
            'challenge_id' => $challenge->id, 'code' => '654321', 'current_password' => 'not-the-password',
        ])->assertUnprocessable()->assertJsonValidationErrors('current_password');
        $this->assertNotNull($challenge->fresh());
        $this->assertSame(0, $challenge->fresh()->attempts);
        $this->assertSame('09120000001', $user->fresh()->phone);
        $this->assertTrue(Hash::check('old-account-password', $user->fresh()->password));
    }

    public function test_phone_change_challenge_cannot_be_used_by_a_different_authenticated_user(): void
    {
        $owner = $this->user();
        $other = $this->user('09120000002');
        $challenge = OtpChallenge::create([
            'id' => (string) Str::ulid(), 'user_id' => $owner->id, 'phone' => '09123456789', 'purpose' => 'phone_change',
            'code_hash' => hash_hmac('sha256', '112233', (string) config('app.key')), 'attempts' => 0, 'expires_at' => now()->addMinutes(5),
        ]);
        $this->actingAs($other)->postJson('/api/auth/phone/change/confirm', [
            'challenge_id' => $challenge->id, 'code' => '112233', 'current_password' => 'old-account-password',
        ])->assertNotFound();
        $this->assertSame('09120000002', $other->fresh()->phone);
        $this->assertSame('09120000001', $owner->fresh()->phone);
        $this->assertSame(0, $challenge->fresh()->attempts);
    }

    public function test_phone_change_blocks_same_number_resends_and_excessive_wrong_codes(): void
    {
        $user = $this->user();
        $this->actingAs($user)->postJson('/api/auth/phone/change/request', ['new_phone' => '09120000001'])->assertUnprocessable();

        $challenge = OtpChallenge::create([
            'id' => (string) Str::ulid(), 'user_id' => $user->id, 'phone' => '09123456789', 'purpose' => 'phone_change',
            'code_hash' => hash_hmac('sha256', '777777', (string) config('app.key')), 'attempts' => 0, 'expires_at' => now()->addMinutes(5),
        ]);
        config(['lms.otp.max_attempts' => 2]);
        $headers = ['X-Forwarded-For' => '192.0.2.80'];
        $this->actingAs($user)->withHeaders($headers)->postJson('/api/auth/phone/change/confirm', [
            'challenge_id' => $challenge->id, 'code' => '000000', 'current_password' => 'old-account-password',
        ])->assertUnprocessable();
        $this->actingAs($user)->withHeaders($headers)->postJson('/api/auth/phone/change/confirm', [
            'challenge_id' => $challenge->id, 'code' => '000001', 'current_password' => 'old-account-password',
        ])->assertUnprocessable();
        $this->actingAs($user)->withHeaders($headers)->postJson('/api/auth/phone/change/confirm', [
            'challenge_id' => $challenge->id, 'code' => '777777', 'current_password' => 'old-account-password',
        ])->assertTooManyRequests();
        $this->assertSame('09120000001', $user->fresh()->phone);
        $this->assertSame(2, $challenge->fresh()->attempts);
    }
}
