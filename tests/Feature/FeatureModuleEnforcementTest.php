<?php

namespace Tests\Feature;

use App\Http\Controllers\Api\AuthController;
use App\Http\Controllers\Api\NotificationSettingsController;
use App\Http\Controllers\Api\OrganizationFeatureController;
use App\Http\Controllers\Api\OtpController;
use App\Http\Controllers\Api\PasswordController;
use App\Http\Controllers\Api\PaymentController;
use App\Http\Controllers\Api\PlatformOrganizationController;
use App\Models\Organization;
use App\Models\OrganizationMembership;
use App\Models\User;
use App\Services\FeatureRegistry;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Tests\TestCase;

class FeatureModuleEnforcementTest extends TestCase
{
    use RefreshDatabase;

    private function organization(string $name = 'Feature school'): Organization
    {
        return Organization::create([
            'id' => (string) Str::ulid(),
            'name' => $name,
            'slug' => Str::slug($name).'-'.Str::lower(Str::random(7)),
            'type' => 'school',
            'status' => 'active',
        ]);
    }

    private function user(string $name): User
    {
        return User::create([
            'id' => (string) Str::ulid(),
            'name' => $name,
            'password' => 'long-test-password',
            'status' => 'active',
            'password_change_required' => false,
        ]);
    }

    private function membership(Organization $organization, User $user, string $role): void
    {
        OrganizationMembership::create([
            'id' => (string) Str::ulid(),
            'organization_id' => $organization->id,
            'user_id' => $user->id,
            'role_key' => $role,
            'permissions' => [],
            'status' => 'active',
        ]);
    }

    public function test_organization_administrator_can_toggle_tenant_module_and_it_is_enforced_on_api_routes(): void
    {
        $organization = $this->organization();
        $admin = $this->user('Module administrator');
        $this->membership($organization, $admin, 'organization_admin');
        $headers = ['X-Organization-ID' => $organization->id, 'X-Organization-Role' => 'organization_admin'];

        $this->actingAs($admin)->withHeaders($headers)->getJson('/api/admin/modules')
            ->assertOk()->assertJsonPath('modules.students.enabled', true);

        $this->actingAs($admin)->withHeaders($headers)->putJson('/api/admin/modules', [
            'features' => ['students' => false],
        ])->assertOk()->assertJsonPath('modules.students.enabled', false);
        $this->assertSame(false, $organization->fresh()->settings['features']['students']);

        $disabledResponse = $this->actingAs($admin)->withHeaders($headers)->getJson('/api/students');
        $disabledResponse->assertNotFound()->assertJsonPath('module', 'students');
        $this->assertStringContainsString('no-store', (string) $disabledResponse->headers->get('Cache-Control'));

        $this->actingAs($admin)->withHeaders($headers)->putJson('/api/admin/modules', [
            'features' => ['students' => true],
        ])->assertOk()->assertJsonPath('modules.students.enabled', true);

        $this->assertDatabaseHas('organizations', ['id' => $organization->id]);
        $this->assertTrue(app(FeatureRegistry::class)->enabled('students', $organization->fresh()));
    }

    public function test_global_disable_cannot_be_overridden_by_tenant_and_blocks_route(): void
    {
        $organization = $this->organization();
        $admin = $this->user('Global feature administrator');
        $this->membership($organization, $admin, 'organization_admin');
        $headers = ['X-Organization-ID' => $organization->id, 'X-Organization-Role' => 'organization_admin'];
        config(['features.modules.students.enabled' => false]);

        $this->actingAs($admin)->withHeaders($headers)->putJson('/api/admin/modules', [
            'features' => ['students' => true],
        ])->assertUnprocessable();

        $this->actingAs($admin)->withHeaders($headers)->getJson('/api/students')
            ->assertNotFound()->assertJsonPath('module', 'students');
        $this->assertFalse(app(FeatureRegistry::class)->enabled('students', $organization->fresh()));
    }

    public function test_tenant_override_blocks_public_family_registration_using_organization_slug(): void
    {
        $organization = $this->organization('Public registration school');
        app(FeatureRegistry::class)->updateOrganization($organization, ['families' => false]);

        $this->postJson('/api/registrations/family', ['organization_slug' => $organization->slug])
            ->assertNotFound()->assertJsonPath('module', 'families');
    }

    public function test_every_api_controller_route_is_classified_as_a_feature_or_explicit_core_action(): void
    {
        $coreActions = [
            AuthController::class.'@login',
            AuthController::class.'@logout',
            AuthController::class.'@me',
            OtpController::class.'@confirmPhoneChange',
            OtpController::class.'@requestCode',
            OtpController::class.'@requestPhoneChange',
            OtpController::class.'@selectAccount',
            OtpController::class.'@verify',
            PasswordController::class.'@change',
            PasswordController::class.'@resetStudent',
            PasswordController::class.'@resetUser',
            PasswordController::class.'@resetWithOtp',
            PaymentController::class.'@callback',
            PlatformOrganizationController::class.'@create',
            PlatformOrganizationController::class.'@index',
            PlatformOrganizationController::class.'@update',
            PlatformOrganizationController::class.'@users',
            OrganizationFeatureController::class.'@publicCatalog',
            OrganizationFeatureController::class.'@index',
            OrganizationFeatureController::class.'@update',
            NotificationSettingsController::class.'@index',
        ];
        $unclassified = [];
        foreach (Route::getRoutes() as $route) {
            $action = $route->getActionName();
            if (str_starts_with($action, 'App\\Http\\Controllers\\Api\\')
                && ! config('features.actions.'.$action)
                && ! in_array($action, $coreActions, true)
                && ! in_array($action, config('features.bypass_actions', []), true)) {
                $unclassified[] = $action.' '.$route->uri();
            }
        }

        $this->assertSame([], $unclassified, 'Every API controller action must be mapped to a module or explicitly exempted.');
    }

    public function test_only_tenant_administrators_can_manage_module_switches(): void
    {
        $organization = $this->organization();
        $staff = $this->user('Feature staff member');
        $this->membership($organization, $staff, 'staff');
        $headers = ['X-Organization-ID' => $organization->id, 'X-Organization-Role' => 'staff'];

        $this->actingAs($staff)->withHeaders($headers)->getJson('/api/modules')->assertOk()->assertJsonPath('modules.students.enabled', true);
        $this->actingAs($staff)->withHeaders($headers)->getJson('/api/admin/modules')->assertForbidden();
        $this->actingAs($staff)->withHeaders($headers)->putJson('/api/admin/modules', [
            'features' => ['students' => false],
        ])->assertForbidden();
    }
}
