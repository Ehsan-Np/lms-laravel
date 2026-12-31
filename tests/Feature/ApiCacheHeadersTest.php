<?php

namespace Tests\Feature;

use App\Models\Organization;
use App\Models\OrganizationMembership;
use App\Models\User;
use App\Services\IdentityHasher;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

class ApiCacheHeadersTest extends TestCase
{
    use RefreshDatabase;

    public function test_login_tokens_and_authenticated_api_payloads_are_never_cacheable(): void
    {
        $organization = Organization::create(['id' => (string) Str::ulid(), 'name' => 'Cache-control school', 'slug' => 'cache-control-'.Str::lower(Str::random(7)), 'type' => 'school', 'status' => 'active']);
        $nationalId = '1234567890';
        $user = User::create(['id' => (string) Str::ulid(), 'name' => 'Cache control user', 'national_id' => $nationalId, 'national_id_hash' => app(IdentityHasher::class)->hash($nationalId), 'password' => 'long-test-password', 'status' => 'active', 'password_change_required' => false]);
        OrganizationMembership::create(['id' => (string) Str::ulid(), 'organization_id' => $organization->id, 'user_id' => $user->id, 'role_key' => 'teacher', 'permissions' => [], 'status' => 'active']);

        $login = $this->postJson('/api/auth/login', ['identifier' => $nationalId, 'password' => 'long-test-password'])->assertOk()->assertHeader('Cache-Control', 'max-age=0, no-store, private')->assertHeader('Pragma', 'no-cache')->assertHeader('Expires', '0');
        $this->withToken($login->json('access_token'))->withHeaders(['X-Organization-ID' => $organization->id, 'X-Organization-Role' => 'teacher'])->getJson('/api/auth/me')->assertOk()->assertHeader('Cache-Control', 'max-age=0, no-store, private')->assertHeader('Pragma', 'no-cache')->assertHeader('Expires', '0');
    }
}
