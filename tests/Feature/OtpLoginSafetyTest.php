<?php

namespace Tests\Feature;

use App\Models\OtpChallenge;
use App\Models\User;
use App\Services\IdentityHasher;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

class OtpLoginSafetyTest extends TestCase
{
    use RefreshDatabase;

    private function user(string $name, string $nationalId, string $phone): User
    {
        return User::create(['id' => (string) Str::ulid(), 'name' => $name, 'national_id' => $nationalId, 'national_id_hash' => app(IdentityHasher::class)->hash($nationalId), 'phone' => $phone, 'password' => 'long-test-password', 'status' => 'active', 'password_change_required' => false]);
    }

    private function challenge(string $phone): OtpChallenge
    {
        return OtpChallenge::create(['id' => (string) Str::ulid(), 'phone' => $phone, 'purpose' => 'login', 'code_hash' => hash_hmac('sha256', '123456', (string) config('app.key')), 'attempts' => 0, 'expires_at' => now()->addMinutes(5)]);
    }

    public function test_single_account_otp_challenge_is_consumed_atomically_with_token_creation(): void
    {
        $this->user('One account', '1000000001', '09123456789');
        $challenge = $this->challenge('09123456789');
        $this->postJson('/api/auth/otp/verify', ['challenge_id' => $challenge->id, 'code' => '123456'])->assertOk()->assertJsonStructure(['access_token', 'user' => ['id']]);
        $this->assertDatabaseMissing('otp_challenges', ['id' => $challenge->id]);
        $this->assertDatabaseCount('personal_access_tokens', 1);
        $this->postJson('/api/auth/otp/verify', ['challenge_id' => $challenge->id, 'code' => '123456'])->assertNotFound();
        $this->assertDatabaseCount('personal_access_tokens', 1);
    }

    public function test_shared_phone_requires_account_selection_and_only_issues_one_token(): void
    {
        $this->user('First account', '1000000002', '09123456789');
        $this->user('Second account', '1000000003', '09123456789');
        $challenge = $this->challenge('09123456789');
        $verified = $this->postJson('/api/auth/otp/verify', ['challenge_id' => $challenge->id, 'code' => '123456'])->assertOk()->assertJsonPath('account_selection_required', true);
        $this->assertDatabaseCount('personal_access_tokens', 0);
        $this->postJson('/api/auth/otp/select-account', ['challenge_id' => $challenge->id, 'national_id' => '1000000002'])->assertOk()->assertJsonStructure(['access_token', 'user' => ['id']]);
        $this->assertDatabaseMissing('otp_challenges', ['id' => $challenge->id]);
        $this->assertDatabaseCount('personal_access_tokens', 1);
        $this->postJson('/api/auth/otp/select-account', ['challenge_id' => $challenge->id, 'national_id' => '1000000003'])->assertNotFound();
        $this->assertDatabaseCount('personal_access_tokens', 1);
    }
}
