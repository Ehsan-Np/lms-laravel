<?php

namespace Tests\Feature;

use App\Models\OtpChallenge;
use App\Models\User;
use App\Services\IdentityHasher;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Tests\TestCase;

class PasswordResetOtpTest extends TestCase
{
    use RefreshDatabase;

    private function user(string $name, string $phone, string $nationalId): User
    {
        $hasher = app(IdentityHasher::class);

        return User::create(['id' => (string) Str::ulid(), 'name' => $name, 'phone' => $phone, 'national_id' => $hasher->normalize($nationalId), 'national_id_hash' => $hasher->hash($nationalId), 'password' => 'old-password-long-enough', 'status' => 'active', 'password_change_required' => false]);
    }

    private function challenge(string $phone): OtpChallenge
    {
        return OtpChallenge::create(['id' => (string) Str::ulid(), 'phone' => $phone, 'purpose' => 'password_reset', 'code_hash' => hash_hmac('sha256', '123456', (string) config('app.key')), 'attempts' => 0, 'expires_at' => now()->addMinutes(5), 'verified_at' => now(), 'provider' => 'test']);
    }

    public function test_verified_phone_can_reset_password_and_revoke_existing_sessions(): void
    {
        $user = $this->user('User', '09125550000', '0012345678');
        $token = $user->createToken('prior-session');
        $challenge = $this->challenge($user->phone);
        $this->postJson('/api/auth/password/reset', ['challenge_id' => $challenge->id, 'password' => 'new-secure-password-123', 'password_confirmation' => 'new-secure-password-123'])->assertOk()->assertJsonPath('status', 'password_reset');
        $user->refresh();
        $this->assertTrue(Hash::check('new-secure-password-123', $user->password));
        $this->assertDatabaseMissing('personal_access_tokens', ['id' => $token->accessToken->id]);
        $this->assertDatabaseMissing('otp_challenges', ['id' => $challenge->id]);
        $this->assertDatabaseHas('password_reset_audits', ['target_user_id' => $user->id, 'actor_type' => 'otp_self_service']);
    }

    public function test_shared_phone_requires_matching_national_id_and_cannot_reuse_challenge(): void
    {
        $first = $this->user('One', '09125550001', '0012345678');
        $second = $this->user('Two', '09125550001', '0098765432');
        $challenge = $this->challenge($first->phone);
        $payload = ['challenge_id' => $challenge->id, 'password' => 'new-secure-password-123', 'password_confirmation' => 'new-secure-password-123'];
        $this->postJson('/api/auth/password/reset', $payload)->assertUnprocessable()->assertJsonValidationErrors('national_id');
        $this->postJson('/api/auth/password/reset', $payload + ['national_id' => '0098765432'])->assertOk();
        $this->assertTrue(Hash::check('new-secure-password-123', $second->fresh()->password));
        $this->assertTrue(Hash::check('old-password-long-enough', $first->fresh()->password));
        $this->postJson('/api/auth/password/reset', $payload + ['national_id' => '0012345678'])->assertNotFound();
    }
}
