<?php

namespace Tests\Feature;

use App\Models\Organization;
use App\Models\OrganizationMembership;
use App\Models\User;
use App\Services\OrganizationRoleCatalog;
use App\Services\PermissionCatalog;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use Tests\TestCase;

class PermissionCatalogTest extends TestCase
{
    use RefreshDatabase;

    private function user(string $name): User
    {
        return User::create(['id' => (string) Str::ulid(), 'name' => $name, 'password' => 'long-test-password', 'status' => 'active', 'password_change_required' => false]);
    }

    private function member(Organization $org, User $user, string $role): void
    {
        OrganizationMembership::create(['id' => (string) Str::ulid(), 'organization_id' => $org->id, 'user_id' => $user->id, 'role_key' => $role, 'permissions' => [], 'status' => 'active']);
    }

    public function test_permission_catalog_is_tenant_admin_only_and_matches_every_supported_key(): void
    {
        $org = Organization::create(['id' => (string) Str::ulid(), 'name' => 'Permission catalog school', 'slug' => 'permission-catalog-'.Str::lower(Str::random(7)), 'type' => 'school', 'status' => 'active']);
        $admin = $this->user('Catalog administrator');
        $teacher = $this->user('Catalog teacher');
        $delegated = $this->user('Catalog delegated manager');
        $this->member($org, $admin, 'school_manager');
        $this->member($org, $teacher, 'teacher');
        $this->member($org, $delegated, 'staff');
        $delegated->memberships()->where('organization_id', $org->id)->firstOrFail()->update(['permissions' => ['memberships.manage' => true]]);
        $headers = ['X-Organization-ID' => $org->id, 'X-Organization-Role' => 'school_manager'];
        $response = $this->actingAs($admin)->withHeaders($headers)->getJson('/api/admin/permission-catalog')->assertOk()->assertHeader('Cache-Control', 'max-age=0, no-store, private');
        $keys = collect($response->json('permissions'))->pluck('key')->all();
        $this->assertSame(PermissionCatalog::KEYS, $keys);
        $this->assertCount(count(PermissionCatalog::KEYS), $response->json('permissions'));
        $this->assertTrue(collect($response->json('permissions'))->every(fn ($permission) => $permission['assignable'] === true));
        $delegatedCatalog = $this->actingAs($delegated)->withHeaders(['X-Organization-ID' => $org->id, 'X-Organization-Role' => 'staff'])->getJson('/api/admin/permission-catalog')->assertOk();
        foreach (OrganizationRoleCatalog::ADMIN_ONLY_PERMISSIONS as $restricted) {
            $this->assertFalse(collect($delegatedCatalog->json('permissions'))->firstWhere('key', $restricted)['assignable']);
        }
        $this->assertTrue(collect($delegatedCatalog->json('permissions'))->firstWhere('key', 'comms.moderate')['assignable']);
        $this->actingAs($teacher)->withHeaders(['X-Organization-ID' => $org->id, 'X-Organization-Role' => 'teacher'])->getJson('/api/admin/permission-catalog')->assertForbidden();
    }

    public function test_every_assignable_permission_has_a_controller_enforcement_reference_and_a_label(): void
    {
        $used = [];
        foreach (File::allFiles(app_path('Http/Controllers/Api')) as $file) {
            $source = file_get_contents($file->getPathname());
            preg_match_all('~hasPermission\s*\(\s*[\'"]([^\'"]+)[\'"]\s*\)~', $source, $permissionCalls);
            preg_match_all('~\$permissions\s*\[\s*[\'"]([^\'"]+)[\'"]\s*\]~', $source, $permissionReads);
            $used = array_merge($used, $permissionCalls[1], $permissionReads[1]);
        }
        $used = array_values(array_unique($used));
        $this->assertSame([], array_values(array_diff(PermissionCatalog::KEYS, $used)), 'Every grantable catalog key must be enforced/read in an API controller.');
        $this->assertSame([], array_values(array_diff($used, PermissionCatalog::KEYS)), 'Controllers must not consume a permission omitted from the grantable catalog.');
        foreach (PermissionCatalog::options() as $option) {
            $this->assertNotSame($option['key'], $option['label'], 'Every grantable key must have an explanatory localized label.');
        }
        $this->assertSame([], array_values(array_diff(OrganizationRoleCatalog::ADMIN_ONLY_PERMISSIONS, PermissionCatalog::KEYS)), 'Every restricted permission must remain a known catalog key.');
    }

    public function test_platform_admin_role_key_is_not_accepted_as_an_organization_membership(): void
    {
        $org = Organization::create(['id' => (string) Str::ulid(), 'name' => 'Role isolation school', 'slug' => 'role-'.Str::lower(Str::random(7)), 'type' => 'school', 'status' => 'active']);
        $user = $this->user('Not platform admin');
        $this->member($org, $user, 'platform_admin');
        $this->actingAs($user)->withHeaders(['X-Organization-ID' => $org->id, 'X-Organization-Role' => 'platform_admin'])->getJson('/api/auth/me')->assertForbidden();
    }

    public function test_delegated_membership_manager_cannot_grant_privileged_roles_or_permissions(): void
    {
        $org = Organization::create(['id' => (string) Str::ulid(), 'name' => 'Delegation school', 'slug' => 'delegate-'.Str::lower(Str::random(7)), 'type' => 'school', 'status' => 'active']);
        $delegated = $this->user('Delegated manager');
        $target = $this->user('Target');
        $this->member($org, $delegated, 'staff');
        OrganizationMembership::where('organization_id', $org->id)->where('user_id', $delegated->id)->update(['permissions' => json_encode(['memberships.manage' => true])]);
        $headers = ['X-Organization-ID' => $org->id, 'X-Organization-Role' => 'staff'];
        $this->actingAs($delegated)->withHeaders($headers)->postJson('/api/admin/memberships', ['user_id' => $target->id, 'role_key' => 'organization_admin'])->assertForbidden();
        $this->actingAs($delegated)->withHeaders($headers)->postJson('/api/admin/memberships', ['user_id' => $target->id, 'role_key' => 'finance'])->assertForbidden();
        $this->actingAs($delegated)->withHeaders($headers)->postJson('/api/admin/memberships', ['user_id' => $target->id, 'role_key' => 'teacher', 'permissions' => ['memberships.manage' => true]])->assertForbidden();
        foreach (OrganizationRoleCatalog::ADMIN_ONLY_PERMISSIONS as $permission) {
            $this->actingAs($delegated)->withHeaders($headers)->postJson('/api/admin/memberships', [
                'user_id' => $target->id, 'role_key' => 'teacher', 'permissions' => [$permission => true],
            ])->assertForbidden();
        }
        $created = $this->actingAs($delegated)->withHeaders($headers)->postJson('/api/admin/memberships', ['user_id' => $target->id, 'role_key' => 'teacher', 'permissions' => ['comms.moderate' => true]])->assertCreated();
        $this->assertTrue($created->json('membership.permissions')['comms.moderate']);
        $this->actingAs($delegated)->withHeaders($headers)->patchJson('/api/admin/memberships/'.$created->json('membership.id'), ['role_key' => 'school_manager'])->assertForbidden();
        $moderator = $this->user('Delegated moderator');
        $granted = $this->actingAs($delegated)->withHeaders($headers)->postJson('/api/admin/memberships', ['user_id' => $moderator->id, 'role_key' => 'staff', 'permissions' => ['comms.moderate' => true]])->assertCreated();
        $this->assertTrue($granted->json('membership.permissions')['comms.moderate']);
    }

    public function test_only_tenant_administrators_can_assign_the_reported_message_moderator_capability(): void
    {
        $org = Organization::create(['id' => (string) Str::ulid(), 'name' => 'Moderator grant school', 'slug' => 'mod-grant-'.Str::lower(Str::random(7)), 'type' => 'school', 'status' => 'active']);
        $admin = $this->user('Moderator grant administrator');
        $moderator = $this->user('Moderator candidate');
        $this->member($org, $admin, 'school_manager');
        $this->member($org, $moderator, 'staff');
        $adminHeaders = ['X-Organization-ID' => $org->id, 'X-Organization-Role' => 'school_manager'];
        $moderatorHeaders = ['X-Organization-ID' => $org->id, 'X-Organization-Role' => 'staff'];
        $this->actingAs($moderator)->withHeaders($moderatorHeaders)->getJson('/api/admin/message-reports')->assertForbidden();
        $this->actingAs($admin)->withHeaders($adminHeaders)->patchJson('/api/admin/memberships/'.OrganizationMembership::where('organization_id', $org->id)->where('user_id', $moderator->id)->firstOrFail()->id, ['permissions' => ['comms.moderate' => true]])->assertOk();
        $this->assertDatabaseHas('organization_memberships', ['organization_id' => $org->id, 'user_id' => $moderator->id, 'permissions' => json_encode(['comms.moderate' => true])]);
        $this->actingAs($moderator)->withHeaders($moderatorHeaders)->getJson('/api/admin/message-reports')->assertOk()->assertJsonPath('total', 0);
        $this->actingAs($admin)->withHeaders($adminHeaders)->patchJson('/api/admin/memberships/'.OrganizationMembership::where('organization_id', $org->id)->where('user_id', $moderator->id)->firstOrFail()->id, ['permissions' => []])->assertOk();
        $this->actingAs($moderator)->withHeaders($moderatorHeaders)->getJson('/api/admin/message-reports')->assertForbidden();
    }

    public function test_tenant_admin_cannot_assign_a_global_platform_account_as_an_organization_member(): void
    {
        $org = Organization::create(['id' => (string) Str::ulid(), 'name' => 'Global account isolation school', 'slug' => 'global-isolation-'.Str::lower(Str::random(7)), 'type' => 'school', 'status' => 'active']);
        $admin = $this->user('Organization administrator');
        $platform = $this->user('Global platform account');
        $platform->update(['is_platform_admin' => true]);
        $this->member($org, $admin, 'organization_admin');
        $headers = ['X-Organization-ID' => $org->id, 'X-Organization-Role' => 'organization_admin'];

        $this->actingAs($admin)->withHeaders($headers)->postJson('/api/admin/memberships', ['user_id' => $platform->id, 'role_key' => 'teacher'])->assertUnprocessable();
        $this->assertDatabaseMissing('organization_memberships', ['organization_id' => $org->id, 'user_id' => $platform->id]);

        $suspended = $this->user('Suspended organization candidate');
        $suspended->update(['status' => 'suspended']);
        $this->actingAs($admin)->withHeaders($headers)->postJson('/api/admin/memberships', ['user_id' => $suspended->id, 'role_key' => 'teacher'])->assertUnprocessable();
        $this->assertDatabaseMissing('organization_memberships', ['organization_id' => $org->id, 'user_id' => $suspended->id]);
    }

    public function test_membership_permissions_reject_unknown_keys_non_boolean_values_and_unenforced_scopes(): void
    {
        $org = Organization::create(['id' => (string) Str::ulid(), 'name' => 'Permissions school', 'slug' => 'perm-'.Str::lower(Str::random(7)), 'type' => 'school', 'status' => 'active']);
        $admin = $this->user('Admin');
        $target = $this->user('Target');
        $this->member($org, $admin, 'organization_admin');
        $headers = ['X-Organization-ID' => $org->id, 'X-Organization-Role' => 'organization_admin'];
        $this->actingAs($admin)->withHeaders($headers)->postJson('/api/admin/memberships', ['user_id' => $target->id, 'role_key' => 'platform_admin'])->assertUnprocessable();
        $this->actingAs($admin)->withHeaders($headers)->postJson('/api/admin/memberships', ['user_id' => $target->id, 'role_key' => 'custom_superuser'])->assertUnprocessable();
        $this->actingAs($admin)->withHeaders($headers)->postJson('/api/admin/memberships', ['user_id' => $target->id, 'role_key' => 'teacher', 'permissions' => ['unknown.admin' => true]])->assertUnprocessable();
        foreach (['exam.take', 'finance.view', 'invoice.pay', 'learning.view', 'student.view'] as $inertCapability) {
            $this->actingAs($admin)->withHeaders($headers)->postJson('/api/admin/memberships', ['user_id' => $target->id, 'role_key' => 'teacher', 'permissions' => [$inertCapability => true]])->assertUnprocessable();
        }
        $this->actingAs($admin)->withHeaders($headers)->postJson('/api/admin/memberships', ['user_id' => $target->id, 'role_key' => 'teacher', 'permissions' => ['students.read' => 'yes']])->assertUnprocessable();
        $this->actingAs($admin)->withHeaders($headers)->postJson('/api/admin/memberships', ['user_id' => $target->id, 'role_key' => 'teacher', 'permissions' => ['students.read' => true], 'scope' => ['student_ids' => [(string) Str::ulid()]]])->assertUnprocessable();
        $response = $this->actingAs($admin)->withHeaders($headers)->postJson('/api/admin/memberships', ['user_id' => $target->id, 'role_key' => 'teacher', 'permissions' => ['students.read' => true], 'scope' => []])->assertCreated();
        $this->assertTrue($response->json('membership.permissions')['students.read']);
        $this->actingAs($admin)->withHeaders($headers)->patchJson('/api/admin/memberships/'.$response->json('membership.id'), ['role_key' => 'platform_admin'])->assertUnprocessable();
        $adminMembership = OrganizationMembership::where('organization_id', $org->id)->where('user_id', $admin->id)->firstOrFail();
        $this->actingAs($admin)->withHeaders($headers)->patchJson('/api/admin/memberships/'.$adminMembership->id, ['status' => 'suspended'])->assertStatus(409);
    }
}
