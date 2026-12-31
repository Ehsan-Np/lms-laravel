<?php

namespace Tests\Feature;

use App\Models\Organization;
use App\Models\OrganizationMembership;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Tests\TestCase;

class PasswordChangeSessionSecurityTest extends TestCase
{
    use RefreshDatabase;

    public function test_password_change_revokes_other_bearer_sessions_and_keeps_the_current_session(): void
    {
        $organization = Organization::create(['id' => (string) Str::ulid(), 'name' => 'Password security school', 'slug' => 'password-security-'.Str::lower(Str::random(7)), 'type' => 'school', 'status' => 'active']);
        $user = User::create(['id' => (string) Str::ulid(), 'name' => 'Password change user', 'password' => 'old-password-long-enough', 'status' => 'active', 'password_change_required' => false]);
        OrganizationMembership::create(['id' => (string) Str::ulid(), 'organization_id' => $organization->id, 'user_id' => $user->id, 'role_key' => 'teacher', 'permissions' => [], 'status' => 'active']);
        $current = $user->createToken('current-session');
        $other = $user->createToken('other-session');
        $headers = ['X-Organization-ID' => $organization->id, 'X-Organization-Role' => 'teacher'];

        $this->withToken($current->plainTextToken)->withHeaders($headers)->postJson('/api/auth/change-password', ['current_password' => 'old-password-long-enough', 'password' => 'new-password-long-enough', 'password_confirmation' => 'new-password-long-enough'])->assertOk();
        $this->assertDatabaseHas('personal_access_tokens', ['id' => $current->accessToken->id]);
        $this->assertDatabaseMissing('personal_access_tokens', ['id' => $other->accessToken->id]);
        $this->withToken($current->plainTextToken)->withHeaders($headers)->getJson('/api/auth/me')->assertOk();
        Auth::forgetGuards();
        $this->withToken($other->plainTextToken)->withHeaders($headers)->getJson('/api/auth/me')->assertUnauthorized();
        $this->assertDatabaseHas('audit_events', ['organization_id' => $organization->id, 'event_key' => 'auth.password_changed']);
    }

    public function test_password_change_requires_the_current_password_unless_a_reset_requires_change(): void
    {
        $organization = Organization::create(['id' => (string) Str::ulid(), 'name' => 'Password verification school', 'slug' => 'password-verification-'.Str::lower(Str::random(7)), 'type' => 'school', 'status' => 'active']);
        $user = User::create(['id' => (string) Str::ulid(), 'name' => 'Password verification user', 'password' => 'old-password-long-enough', 'status' => 'active', 'password_change_required' => false]);
        OrganizationMembership::create(['id' => (string) Str::ulid(), 'organization_id' => $organization->id, 'user_id' => $user->id, 'role_key' => 'teacher', 'permissions' => [], 'status' => 'active']);
        $token = $user->createToken('password-check');
        $headers = ['X-Organization-ID' => $organization->id, 'X-Organization-Role' => 'teacher'];

        $this->withToken($token->plainTextToken)->withHeaders($headers)->postJson('/api/auth/change-password', ['password' => 'new-password-long-enough', 'password_confirmation' => 'new-password-long-enough'])->assertUnprocessable()->assertJsonValidationErrors('current_password');
        $this->assertTrue(Hash::check('old-password-long-enough', $user->fresh()->password));

        $user->update(['password_change_required' => true]);
        Auth::forgetGuards();
        $this->withToken($token->plainTextToken)->withHeaders($headers)->postJson('/api/auth/change-password', ['password' => 'replacement-password-long-enough', 'password_confirmation' => 'replacement-password-long-enough'])->assertOk();
        $this->assertFalse((bool) $user->fresh()->password_change_required);
        $this->assertTrue(Hash::check('replacement-password-long-enough', $user->fresh()->password));
    }
}
