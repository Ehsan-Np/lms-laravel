<?php

namespace Tests\Feature;

use App\Models\Organization;
use App\Models\OrganizationMembership;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

class AdminEndpointRoleMatrixTest extends TestCase
{
    use RefreshDatabase;

    public function test_read_only_admin_surfaces_match_the_role_permission_matrix(): void
    {
        $org = Organization::create(['id' => (string) Str::ulid(), 'name' => 'Authorization matrix school', 'slug' => 'auth-matrix-'.Str::lower(Str::random(7)), 'type' => 'school', 'status' => 'active']);
        $roles = ['organization_admin', 'school_manager', 'finance', 'teacher', 'staff', 'guardian', 'student'];
        $actors = [];
        foreach ($roles as $role) {
            $user = User::create(['id' => (string) Str::ulid(), 'name' => 'Matrix '.$role, 'password' => 'matrix-test-password', 'status' => 'active', 'password_change_required' => false]);
            OrganizationMembership::create(['id' => (string) Str::ulid(), 'organization_id' => $org->id, 'user_id' => $user->id, 'role_key' => $role, 'permissions' => [], 'status' => 'active']);
            $actors[$role] = $user;
        }
        $platformAdmin = User::create(['id' => (string) Str::ulid(), 'name' => 'Matrix platform admin', 'password' => 'matrix-test-password', 'status' => 'active', 'password_change_required' => false, 'is_platform_admin' => true]);
        $actors['platform_admin'] = $platformAdmin;

        $routes = [
            '/api/admin/permission-catalog' => ['organization_admin', 'school_manager', 'platform_admin'],
            '/api/admin/memberships' => ['organization_admin', 'school_manager', 'platform_admin'],
            '/api/admin/notification-settings' => ['organization_admin', 'school_manager', 'platform_admin'],
            '/api/admin/registrations' => ['organization_admin', 'school_manager', 'platform_admin'],
            '/api/admin/audit-events' => ['organization_admin', 'school_manager', 'platform_admin'],
            '/api/admin/payments' => ['organization_admin', 'school_manager', 'finance', 'platform_admin'],
            '/api/admin/classrooms' => ['organization_admin', 'school_manager', 'platform_admin'],
        ];
        foreach ($actors as $role => $actor) {
            $headers = ['X-Organization-ID' => $org->id, 'X-Organization-Role' => $role];
            foreach ($routes as $uri => $allowedRoles) {
                $response = $this->actingAs($actor)->withHeaders($headers)->getJson($uri);
                if (in_array($role, $allowedRoles, true)) {
                    $response->assertOk();
                } else {
                    $this->assertContains($response->status(), [403, 404], "Unexpected status for role={$role}; endpoint={$uri}; body={$response->getContent()}");
                }
            }
        }
    }
}
