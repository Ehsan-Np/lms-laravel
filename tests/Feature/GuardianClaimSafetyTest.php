<?php

namespace Tests\Feature;

use App\Models\Family;
use App\Models\FamilyGuardian;
use App\Models\Organization;
use App\Models\OtpChallenge;
use App\Models\User;
use App\Services\IdentityHasher;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

class GuardianClaimSafetyTest extends TestCase
{
    use RefreshDatabase;

    public function test_verified_claim_challenge_links_guardian_and_creates_token_once(): void
    {
        $org = Organization::create(['id' => (string) Str::ulid(), 'name' => 'Claim school', 'slug' => 'claim-'.Str::lower(Str::random(7)), 'type' => 'school', 'status' => 'active']);
        $creator = User::create(['id' => (string) Str::ulid(), 'name' => 'School admin', 'password' => 'long-test-password', 'status' => 'active', 'password_change_required' => false]);
        $family = Family::create(['id' => (string) Str::ulid(), 'organization_id' => $org->id, 'created_by' => $creator->id, 'title' => 'Family', 'registration_status' => 'approved']);
        $nationalId = '1234567890';
        $phone = '09123456789';
        $guardian = FamilyGuardian::create(['id' => (string) Str::ulid(), 'family_id' => $family->id, 'name' => 'Guardian', 'national_id' => $nationalId, 'national_id_hash' => app(IdentityHasher::class)->hash($nationalId), 'phone' => $phone, 'relationship' => 'mother', 'is_primary' => false, 'is_deceased' => false, 'can_pay' => true, 'can_view_financials' => true, 'verification_status' => 'declared']);
        $challenge = OtpChallenge::create(['id' => (string) Str::ulid(), 'phone' => $phone, 'purpose' => 'guardian_claim', 'code_hash' => hash_hmac('sha256', '123456', (string) config('app.key')), 'attempts' => 0, 'verified_at' => now(), 'expires_at' => now()->addMinutes(5)]);
        $response = $this->postJson('/api/auth/guardian/claim', ['challenge_id' => $challenge->id, 'national_id' => $nationalId])->assertOk()->assertJsonStructure(['access_token', 'user' => ['id']]);
        $this->assertNotEmpty($response->json('access_token'));
        $this->assertDatabaseMissing('otp_challenges', ['id' => $challenge->id]);
        $this->assertDatabaseHas('family_guardians', ['id' => $guardian->id, 'user_id' => $response->json('user.id'), 'verification_status' => 'otp_verified']);
        $this->assertDatabaseCount('personal_access_tokens', 1);
        $this->postJson('/api/auth/guardian/claim', ['challenge_id' => $challenge->id, 'national_id' => $nationalId])->assertNotFound();
        $this->assertDatabaseCount('personal_access_tokens', 1);
    }
}
