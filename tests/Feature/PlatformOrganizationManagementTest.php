<?php

namespace Tests\Feature;

use App\Models\Organization;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

class PlatformOrganizationManagementTest extends TestCase
{
    use RefreshDatabase;

    private function organization(string $name, string $slug, string $status = 'active'): Organization
    {
        return Organization::query()->create([
            'id' => (string) Str::ulid(),
            'name' => $name,
            'slug' => $slug,
            'type' => 'school',
            'status' => $status,
        ]);
    }

    private function user(string $name, array $attributes = []): User
    {
        return User::query()->create(array_merge([
            'id' => (string) Str::ulid(),
            'name' => $name,
            'email' => Str::lower(Str::random(8)).'@example.test',
            'phone' => '09'.random_int(100000000, 999999999),
            'national_id' => (string) random_int(1000000000, 9999999999),
            'password' => 'test-password-with-sufficient-length',
            'status' => 'active',
            'is_platform_admin' => false,
            'password_change_required' => false,
        ], $attributes));
    }

    public function test_organization_directory_filters_by_search_and_lifecycle_status(): void
    {
        $platformAdmin = $this->user('Platform operator', ['is_platform_admin' => true]);
        $this->organization('North Learning Center', 'north-learning', 'suspended');
        $this->organization('North School', 'north-school', 'active');
        $this->organization('South School', 'south-school', 'suspended');

        $this->actingAs($platformAdmin)
            ->getJson('/api/platform/organizations?q=North&status=suspended')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.slug', 'north-learning')
            ->assertJsonPath('data.0.status', 'suspended')
            ->assertJsonPath('data.0.memberships_count', 0)
            ->assertJsonPath('data.0.students_count', 0);
    }

    public function test_organization_directory_has_bounded_pages_for_large_tenant_lists(): void
    {
        $platformAdmin = $this->user('Platform operator', ['is_platform_admin' => true]);
        for ($index = 1; $index <= 26; $index++) {
            $this->organization('School '.$index, 'school-'.$index);
        }

        $firstPage = $this->actingAs($platformAdmin)->getJson('/api/platform/organizations?page=1');
        $firstPage->assertOk()
            ->assertJsonPath('per_page', 25)
            ->assertJsonPath('current_page', 1)
            ->assertJsonPath('last_page', 2)
            ->assertJsonPath('total', 26)
            ->assertJsonCount(25, 'data');

        $this->getJson('/api/platform/organizations?page=2')
            ->assertOk()
            ->assertJsonPath('current_page', 2)
            ->assertJsonCount(1, 'data');
    }

    public function test_platform_admin_user_picker_filters_active_non_platform_accounts_and_returns_minimal_data(): void
    {
        $platformAdmin = $this->user('Platform operator', ['is_platform_admin' => true]);
        $candidate = $this->user('Candidate Manager', ['email' => 'candidate.manager@example.test']);
        $this->user('Suspended Candidate', ['status' => 'suspended']);
        $this->user('Global Operator', ['is_platform_admin' => true, 'email' => 'global.operator@example.test']);
        $this->user('Unrelated Active User', ['email' => 'other@example.test']);

        $this->actingAs($platformAdmin)
            ->getJson('/api/platform/users?q=Candidate')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $candidate->id)
            ->assertJsonPath('data.0.name', 'Candidate Manager')
            ->assertJsonPath('data.0.email', 'candidate.manager@example.test')
            ->assertJsonMissingPath('data.0.phone')
            ->assertJsonMissingPath('data.0.national_id')
            ->assertJsonMissingPath('data.0.password')
            ->assertJsonMissingPath('data.0.is_platform_admin');

        $this->actingAs($platformAdmin)
            ->getJson('/api/platform/users?q=other@example.test')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.email', 'other@example.test');
    }

    public function test_like_wildcards_cannot_turn_a_search_into_an_unfiltered_user_directory(): void
    {
        $platformAdmin = $this->user('Platform operator', ['is_platform_admin' => true]);
        $this->user('First Candidate');
        $this->user('Second Candidate');

        $this->actingAs($platformAdmin)
            ->getJson('/api/platform/users?q=%25')
            ->assertOk()
            ->assertJsonCount(0, 'data');
    }

    public function test_platform_admin_can_create_tenant_and_initial_admin_with_audit_atomically(): void
    {
        $platformAdmin = $this->user('Platform operator', ['is_platform_admin' => true]);
        $initialAdmin = $this->user('Initial School Admin');

        $response = $this->actingAs($platformAdmin)->postJson('/api/platform/organizations', [
            'name' => 'North School',
            'slug' => 'north-school',
            'type' => 'school',
            'domain' => 'north.example.test',
            'admin_user_id' => $initialAdmin->id,
        ]);

        $response->assertCreated()
            ->assertJsonPath('organization.name', 'North School')
            ->assertJsonPath('organization.slug', 'north-school')
            ->assertJsonPath('organization.status', 'active');

        $organizationId = $response->json('organization.id');
        $this->assertDatabaseHas('organizations', [
            'id' => $organizationId,
            'slug' => 'north-school',
            'domain' => 'north.example.test',
            'status' => 'active',
        ]);
        $this->assertDatabaseHas('organization_memberships', [
            'organization_id' => $organizationId,
            'user_id' => $initialAdmin->id,
            'role_key' => 'organization_admin',
            'status' => 'active',
        ]);
        $this->assertDatabaseHas('audit_events', [
            'event_key' => 'platform.organization_created',
            'subject_id' => $organizationId,
        ]);
    }

    public function test_platform_admin_can_suspend_and_reactivate_organization_with_audit(): void
    {
        $platformAdmin = $this->user('Platform operator', ['is_platform_admin' => true]);
        $organization = $this->organization('Lifecycle School', 'lifecycle-school');

        $this->actingAs($platformAdmin)
            ->patchJson('/api/platform/organizations/'.$organization->id, [
                'status' => 'suspended',
                'domain' => 'paused.example.test',
            ])
            ->assertOk()
            ->assertJsonPath('organization.status', 'suspended')
            ->assertJsonPath('organization.domain', 'paused.example.test');

        $this->assertDatabaseHas('organizations', ['id' => $organization->id, 'status' => 'suspended']);
        $this->assertDatabaseHas('audit_events', ['event_key' => 'platform.organization_updated', 'subject_id' => $organization->id]);

        $this->actingAs($platformAdmin)
            ->patchJson('/api/platform/organizations/'.$organization->id, ['status' => 'active'])
            ->assertOk()
            ->assertJsonPath('organization.status', 'active');
    }

    public function test_platform_admin_cannot_suspend_the_tenant_context_used_by_current_request(): void
    {
        $platformAdmin = $this->user('Platform operator', ['is_platform_admin' => true]);
        $organization = $this->organization('Protected Active Tenant', 'protected-active-tenant');

        $this->actingAs($platformAdmin)->withHeaders(['X-Organization-ID' => $organization->id])
            ->patchJson('/api/platform/organizations/'.$organization->id, ['status' => 'suspended'])
            ->assertConflict();

        $this->assertDatabaseHas('organizations', ['id' => $organization->id, 'status' => 'active']);
    }

    public function test_global_platform_account_cannot_be_assigned_as_a_tenant_admin(): void
    {
        $platformAdmin = $this->user('Platform operator', ['is_platform_admin' => true]);
        $this->actingAs($platformAdmin)->postJson('/api/platform/organizations', [
            'name' => 'Invalid Tenant',
            'slug' => 'invalid-tenant',
            'admin_user_id' => $platformAdmin->id,
        ])->assertUnprocessable();

        $this->assertDatabaseMissing('organizations', ['slug' => 'invalid-tenant']);
        $this->assertDatabaseMissing('organization_memberships', [
            'user_id' => $platformAdmin->id,
            'role_key' => 'organization_admin',
        ]);
    }

    public function test_custom_domains_are_normalized_and_urls_or_ports_are_rejected(): void
    {
        $platformAdmin = $this->user('Platform operator', ['is_platform_admin' => true]);
        $organization = $this->organization('Domain Normalization School', 'domain-normalization-school');

        $this->actingAs($platformAdmin)->patchJson('/api/platform/organizations/'.$organization->id, [
            'domain' => 'SCHOOL.EXAMPLE.TEST.',
        ])->assertOk()->assertJsonPath('organization.domain', 'school.example.test');

        $this->patchJson('/api/platform/organizations/'.$organization->id, [
            'domain' => 'https://school.example.test:8443/path',
        ])->assertUnprocessable()->assertJsonValidationErrors('domain');

        $this->assertDatabaseHas('organizations', ['id' => $organization->id, 'domain' => 'school.example.test']);
    }

    public function test_tenant_member_cannot_query_platform_user_directory(): void
    {
        $user = $this->user('Tenant member');

        $this->actingAs($user)->getJson('/api/platform/users')->assertForbidden();
    }
}
