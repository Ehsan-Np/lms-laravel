<?php

namespace Tests\Feature;

use App\Http\Middleware\ApplyCustomizationToApiMessages;
use App\Models\Organization;
use App\Models\OrganizationMembership;
use App\Models\User;
use App\Services\CustomizationService;
use App\Services\IdentityHasher;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class TenantCustomizationTest extends TestCase
{
    use RefreshDatabase;

    private function organization(string $slug, ?string $domain = null): Organization
    {
        return Organization::query()->create([
            'id' => (string) Str::ulid(),
            'name' => ucfirst($slug),
            'slug' => $slug,
            'domain' => $domain,
            'type' => 'school',
            'status' => 'active',
        ]);
    }

    private function user(string $role, Organization $organization, bool $platform = false): User
    {
        $nationalId = (string) random_int(1000000000, 9999999999);
        $user = User::query()->create([
            'id' => (string) Str::ulid(),
            'name' => 'Customization '.$role,
            'national_id' => $nationalId,
            'national_id_hash' => app(IdentityHasher::class)->hash($nationalId),
            'email' => Str::lower(Str::random(8)).'@example.test',
            'password' => 'Test-Password-2026!',
            'status' => 'active',
            'is_platform_admin' => $platform,
            'password_change_required' => false,
        ]);
        if (! $platform) {
            OrganizationMembership::query()->create([
                'id' => (string) Str::ulid(),
                'organization_id' => $organization->id,
                'user_id' => $user->id,
                'role_key' => $role,
                'permissions' => [],
                'status' => 'active',
            ]);
        }

        return $user;
    }

    public function test_public_branding_resolves_only_an_active_exact_host_and_uses_safe_defaults(): void
    {
        $organization = $this->organization('north-school', 'school.example.test');
        $organization->forceFill(['branding' => ['app_name' => 'North Campus', 'primary_color' => '#123abc', 'logo_url' => 'https://tracker.example/image.svg', 'unknown_key' => 'do-not-return']])->save();

        $this->getJson('http://school.example.test/api/public/customization')
            ->assertOk()
            ->assertJsonPath('organization_id', $organization->id)
            ->assertJsonPath('branding.app_name', 'North Campus')
            ->assertJsonPath('branding.primary_color', '#123abc')
            ->assertJsonPath('branding.logo_url', '')
            ->assertJsonMissingPath('branding.unknown_key')
            ->assertHeader('Vary', 'Host');

        $this->getJson('http://other.example.test/api/public/customization')
            ->assertOk()
            ->assertJsonPath('organization_id', null)
            ->assertJsonPath('branding.app_name', config('app.name'));
    }

    public function test_tenant_administrator_can_change_branding_but_not_arbitrary_external_assets(): void
    {
        $organization = $this->organization('north-school');
        $manager = $this->user('school_manager', $organization);
        $headers = ['X-Organization-ID' => $organization->id, 'X-Organization-Role' => 'school_manager'];

        $this->actingAs($manager)->withHeaders($headers)->putJson('http://localhost/api/admin/customization/branding', [
            'app_name' => 'آموزشگاه آفتاب',
            'primary_color' => '#1568cc',
            'accent_color' => '#11aa88',
            'logo_url' => '/branding/north-logo.svg',
        ])->assertOk()->assertJsonPath('branding.app_name', 'آموزشگاه آفتاب')->assertJsonPath('branding.primary_color', '#1568cc');

        $this->assertDatabaseHas('organizations', ['id' => $organization->id]);
        $this->assertSame('/branding/north-logo.svg', $organization->fresh()->branding['logo_url']);

        $this->actingAs($manager)->withHeaders($headers)->putJson('http://localhost/api/admin/customization/branding', [
            'logo_url' => 'https://external.example/logo.svg',
        ])->assertUnprocessable()->assertJsonValidationErrors('logo_url');
    }

    public function test_global_and_tenant_text_overrides_are_isolated_and_audited(): void
    {
        $north = $this->organization('north-school', 'north.example.test');
        $south = $this->organization('south-school', 'south.example.test');
        $northManager = $this->user('school_manager', $north);
        $platform = $this->user('platform_admin', $north, true);
        $northHeaders = ['X-Organization-ID' => $north->id, 'X-Organization-Role' => 'school_manager'];

        $this->actingAs($platform)->putJson('http://localhost/api/platform/customization/texts', [
            'source_text' => 'ذخیره',
            'replacement_text' => 'Save globally',
            'locale' => 'fa',
        ])->assertOk()->assertJsonPath('text_overrides.ذخیره', 'Save globally');

        $this->actingAs($northManager)->withHeaders($northHeaders)->putJson('http://localhost/api/admin/customization/texts', [
            'source_text' => 'ذخیره',
            'replacement_text' => 'ثبت در شمال',
            'locale' => 'fa',
        ])->assertOk()->assertJsonPath('text_overrides.ذخیره', 'ثبت در شمال');

        $this->getJson('http://north.example.test/api/public/customization')
            ->assertOk()->assertJsonPath('text_overrides.ذخیره', 'ثبت در شمال');
        $this->getJson('http://south.example.test/api/public/customization')
            ->assertOk()->assertJsonPath('text_overrides.ذخیره', 'Save globally');

        $this->actingAs($northManager)->withHeaders($northHeaders)->putJson('http://localhost/api/admin/customization/texts', [
            'source_text' => 'ذخیره',
            'replacement_text' => '',
        ])->assertOk()->assertJsonPath('text_overrides.ذخیره', 'Save globally');
    }

    public function test_tenant_role_header_cannot_replace_a_real_membership(): void
    {
        $memberOrganization = $this->organization('member-school');
        $targetOrganization = $this->organization('target-school');
        $teacher = $this->user('teacher', $memberOrganization);

        $this->actingAs($teacher)->withHeaders([
            'X-Organization-ID' => $targetOrganization->id,
            'X-Organization-Role' => 'school_manager',
        ])->getJson('/api/admin/customization')->assertForbidden();
    }

    public function test_api_messages_and_validation_errors_use_tenant_text_overrides(): void
    {
        $organization = $this->organization('message-customization-school');
        app(CustomizationService::class)->saveText(
            $organization->id,
            'Synthetic response',
            'متن سفارشی',
            'fa',
            null,
        );
        $this->assertDatabaseHas('custom_text_overrides', ['scope_key' => $organization->id, 'source_text' => 'Synthetic response', 'replacement_text' => 'متن سفارشی']);
        $this->assertSame(['Synthetic response' => 'متن سفارشی'], app(CustomizationService::class)->textOverrides($organization->id));
        $this->assertSame('متن سفارشی', app(CustomizationService::class)->translate('Synthetic response', $organization->id));
        $request = Request::create('/api/_test/customized-messages', 'GET');
        $request->attributes->set('organization', $organization);
        $response = app(ApplyCustomizationToApiMessages::class)->handle(
            $request,
            fn () => response()->json(['message' => 'Synthetic response', 'errors' => ['name' => ['Synthetic response']]]),
        );
        $this->assertSame('متن سفارشی', $response->getData(true)['message']);
        $this->assertSame('متن سفارشی', $response->getData(true)['errors']['name'][0]);

        $errorRequest = Request::create('/api/_test/validation-error', 'POST');
        $errorRequest->headers->set('Accept', 'application/json');
        $errorRequest->attributes->set('organization', $organization);
        $errorResponse = app(ApplyCustomizationToApiMessages::class)->handle(
            $errorRequest,
            fn () => throw ValidationException::withMessages(['name' => 'Synthetic response']),
        );
        $this->assertSame('متن سفارشی', $errorResponse->getData(true)['errors']['name'][0]);
    }

    public function test_custom_domain_login_selects_its_organization_and_domain_cannot_be_overridden_by_header(): void
    {
        $north = $this->organization('north-school', 'north.example.test');
        $south = $this->organization('south-school', 'south.example.test');
        $nationalId = '5551234567';
        $teacher = User::query()->create([
            'id' => (string) Str::ulid(),
            'name' => 'Domain Teacher',
            'national_id' => $nationalId,
            'national_id_hash' => app(IdentityHasher::class)->hash($nationalId),
            'password' => 'Teacher-Domain-Password-2026!',
            'status' => 'active',
            'password_change_required' => false,
        ]);
        OrganizationMembership::query()->create([
            'id' => (string) Str::ulid(), 'organization_id' => $north->id, 'user_id' => $teacher->id,
            'role_key' => 'teacher', 'permissions' => [], 'status' => 'active',
        ]);

        $this->postJson('http://north.example.test/api/auth/login', [
            'identifier' => $nationalId,
            'password' => 'Teacher-Domain-Password-2026!',
        ])->assertOk()->assertJsonPath('active_context', $north->id);

        $this->actingAs($teacher)->withHeaders(['X-Organization-ID' => $south->id, 'X-Organization-Role' => 'teacher'])
            ->getJson('http://north.example.test/api/auth/me')
            ->assertStatus(421);
    }
}
