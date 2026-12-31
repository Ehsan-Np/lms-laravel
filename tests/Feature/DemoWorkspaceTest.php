<?php

namespace Tests\Feature;

use App\Models\Organization;
use App\Models\User;
use App\Services\CustomizationService;
use App\Services\DemoEnvironmentGuard;
use App\Services\DemoSettingsService;
use App\Services\DemoWorkspaceManager;
use App\Services\IdentityHasher;
use Database\Seeders\DemoSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Tests\TestCase;

class DemoWorkspaceTest extends TestCase
{
    use RefreshDatabase;

    private function installedRoot(): Organization
    {
        $organization = Organization::query()->create([
            'id' => (string) Str::ulid(), 'name' => 'مدرسهٔ اصلی', 'slug' => 'real-school', 'type' => 'school', 'status' => 'active',
        ]);
        $nationalId = '1234567890';
        $admin = User::query()->create([
            'id' => (string) Str::ulid(), 'name' => 'مدیر اصلی', 'national_id' => $nationalId,
            'national_id_hash' => app(IdentityHasher::class)->hash($nationalId), 'email' => 'root@example.test',
            'password' => 'Strong-Test-Password-2026!', 'status' => 'active', 'is_platform_admin' => true,
        ]);
        DB::table('lms_installations')->insert([
            'id' => 1, 'organization_id' => $organization->id, 'admin_user_id' => $admin->id,
            'installed_at' => now(), 'created_at' => now(), 'updated_at' => now(),
        ]);

        return $organization;
    }

    public function test_demo_seed_builds_synthetic_role_accounts_and_representative_learning_data(): void
    {
        config([
            'demo.enabled' => true,
            'demo.organization_slug' => 'schoolyar-demo',
            'demo.password' => 'Demo-Only-2026!',
            'demo.domain' => 'demo.example.test',
        ]);
        $guard = \Mockery::mock(DemoEnvironmentGuard::class);
        $guard->shouldReceive('assertDemoDatabase')->once();

        app(DemoSeeder::class)->run($guard);
        app(DemoSettingsService::class)->setDemoEnabled(true);

        $organization = Organization::query()->where('slug', 'schoolyar-demo')->firstOrFail();
        $this->assertSame('active', $organization->status);
        $this->assertSame('demo.example.test', $organization->domain);
        $this->assertSame(6, $organization->memberships()->count());
        $this->assertDatabaseCount('lms_installations', 0);
        $this->assertDatabaseCount('students', 3);
        $this->assertDatabaseCount('attendance_records', 3);
        $this->assertDatabaseCount('grade_entries', 3);
        $this->assertDatabaseCount('exam_questions', 1);
        $this->assertDatabaseCount('library_loans', 1);
        $this->assertDatabaseCount('transport_assignments', 1);
        $this->assertDatabaseCount('timetable_periods', 3);
        $this->assertDatabaseCount('timetable_entries', 3);
        $this->assertDatabaseHas('notification_rules', ['organization_id' => $organization->id, 'event_key' => 'demo.sample']);
        $this->assertDatabaseCount('organization_integrations', 6);
        $this->assertDatabaseHas('organization_integrations', ['organization_id' => $organization->id, 'provider' => 'sms_kavenegar', 'enabled' => false]);

        $manager = $organization->memberships()->where('role_key', 'school_manager')->with('user')->firstOrFail()->user;
        $this->assertTrue(Hash::check('Demo-School-2026!', $manager->password));
        $this->assertStringEndsWith('.invalid', $manager->email);

        $this->getJson('/api/public/demo-accounts')->assertOk()
            ->assertJsonCount(8, 'accounts')
            ->assertJsonPath('accounts.2.password', 'Demo-School-2026!')
            ->assertJsonPath('organization.id', $organization->id)
            ->assertHeader('Cache-Control', 'max-age=0, no-store, private');
    }

    public function test_installed_app_can_import_and_remove_only_the_marked_demo_tenant(): void
    {
        config(['demo.enabled' => true, 'demo.reset_enabled' => true, 'demo.organization_slug' => 'schoolyar-demo', 'demo.domain' => 'demo.example.test']);
        $root = $this->installedRoot();
        $rootAdmin = User::query()->where('email', 'root@example.test')->firstOrFail();

        $demo = app(DemoWorkspaceManager::class)->import();
        $this->assertSame('schoolyar-demo', $demo->slug);
        $this->assertDatabaseHas('organizations', ['id' => $root->id, 'slug' => 'real-school']);
        $this->assertDatabaseHas('lms_installations', ['id' => 1, 'organization_id' => $root->id, 'admin_user_id' => $rootAdmin->id]);
        $this->assertDatabaseHas('organizations', ['id' => $demo->id, 'slug' => 'schoolyar-demo']);

        $this->assertTrue(app(DemoWorkspaceManager::class)->remove());
        $this->assertDatabaseMissing('organizations', ['slug' => 'schoolyar-demo']);
        $this->assertDatabaseHas('organizations', ['id' => $root->id, 'slug' => 'real-school']);
        $this->assertDatabaseHas('lms_installations', ['id' => 1, 'organization_id' => $root->id, 'admin_user_id' => $rootAdmin->id]);
        $this->assertDatabaseHas('users', ['id' => $rootAdmin->id, 'email' => 'root@example.test']);
        $this->assertDatabaseMissing('users', ['email' => 'teacher@demo.schoolyar.invalid']);
    }

    public function test_demo_commands_refuse_uninstalled_apps_before_touching_existing_rows(): void
    {
        config([
            'demo.enabled' => true,
            'demo.reset_enabled' => true,
        ]);
        $organization = Organization::query()->create([
            'id' => (string) Str::ulid(),
            'name' => 'Keep this production-like row',
            'slug' => 'keep-existing-row',
            'type' => 'school',
            'status' => 'active',
        ]);

        $this->assertSame(1, Artisan::call('schoolyar:demo-seed'));
        $this->assertSame(1, Artisan::call('schoolyar:demo-reset', ['--force' => true]));
        $this->assertDatabaseHas('organizations', ['id' => $organization->id, 'slug' => 'keep-existing-row']);
    }

    public function test_direct_demo_seeder_invocation_also_requires_an_installed_app(): void
    {
        config(['demo.enabled' => true]);

        $this->expectException(\RuntimeException::class);
        app(DemoSeeder::class)->run(app(DemoEnvironmentGuard::class));
    }

    public function test_platform_admin_can_control_each_public_demo_identifier_and_password(): void
    {
        config(['demo.enabled' => true, 'demo.organization_slug' => 'schoolyar-demo', 'demo.domain' => 'demo.example.test']);
        $guard = \Mockery::mock(DemoEnvironmentGuard::class);
        $guard->shouldReceive('assertDemoDatabase')->once();
        app(DemoSeeder::class)->run($guard);
        app(DemoSettingsService::class)->setDemoEnabled(true);
        $platformAdmin = User::query()->where('email', 'platform_admin@demo.schoolyar.invalid')->firstOrFail();

        $this->actingAs($platformAdmin)->putJson('/api/platform/demo-settings', [
            'accounts' => [
                'teacher' => ['show_username' => false, 'show_password' => false],
                'guardian' => ['show_password' => false],
            ],
        ])->assertOk()->assertJsonPath('settings.accounts.teacher.show_username', false);

        $public = $this->getJson('/api/public/demo-accounts')->assertOk()->assertJsonCount(7, 'accounts');
        $accounts = collect($public->json('accounts'))->keyBy('role');
        $this->assertFalse($accounts->has('teacher'));
        $this->assertArrayNotHasKey('password', $accounts['guardian']);
        $this->assertArrayHasKey('identifier', $accounts['guardian']);
        $this->assertSame('Demo-School-2026!', $accounts['school_manager']['password']);
    }

    public function test_demo_settings_can_hide_the_login_panel_and_disable_tenant_customization(): void
    {
        config(['demo.enabled' => true, 'demo.organization_slug' => 'schoolyar-demo', 'demo.domain' => 'demo.example.test']);
        $guard = \Mockery::mock(DemoEnvironmentGuard::class);
        $guard->shouldReceive('assertDemoDatabase')->once();
        app(DemoSeeder::class)->run($guard);
        $organization = Organization::query()->where('slug', 'schoolyar-demo')->firstOrFail();
        app(DemoSettingsService::class)->update(['demo_enabled' => true, 'login_panel_enabled' => false, 'customization_enabled' => false], null);
        app(CustomizationService::class)->saveText($organization->id, 'متن منبع', 'متن سفارشی دمو', 'fa', null);

        $this->getJson('/api/public/demo-accounts')->assertOk()->assertJsonPath('panel_enabled', false)->assertJsonCount(0, 'accounts');
        $this->getJson('http://demo.example.test/api/public/customization')->assertOk()
            ->assertJsonPath('branding.app_name', config('app.name'))
            ->assertJsonMissingPath('text_overrides.متن منبع');
    }

    public function test_public_demo_credentials_endpoint_is_absent_when_demo_mode_is_disabled(): void
    {
        config(['demo.enabled' => false]);

        $this->getJson('/api/public/demo-accounts')->assertNotFound();
    }
}
