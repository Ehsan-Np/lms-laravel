<?php

namespace Tests\Feature;

use App\Http\Middleware\RequireActiveAccount;
use App\Http\Middleware\ResolveTenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\Route;
use Tests\Support\ApiEndpointSecurityMatrix;
use Tests\TestCase;

class EndpointSecurityInventoryTest extends TestCase
{
    use RefreshDatabase;

    public function test_every_api_route_has_a_declared_exposure_class_controller_test_anchor_and_security_boundary_suite(): void
    {
        $checked = 0;
        $actions = [];
        $boundaryTypes = [];
        foreach (Route::getRoutes() as $route) {
            $uri = $route->uri();
            if (! str_starts_with($uri, 'api/')) {
                continue;
            }
            $action = $route->getActionName();
            $this->assertStringContainsString('@', $action, "API route {$uri} must resolve to an auditable controller method.");
            [$controller, $method] = explode('@', $action, 2);
            $reflection = new \ReflectionMethod($controller, $method);
            $controllerName = class_basename($controller);
            $testAnchors = ApiEndpointSecurityMatrix::CONTROLLER_TESTS[$controllerName] ?? null;
            $this->assertNotEmpty($testAnchors, "{$controllerName}@{$method} has no declared Feature-test anchor.");
            foreach ($testAnchors as $testFile) {
                $this->assertFileExists(base_path('tests/Feature/'.$testFile), "Missing controller test anchor {$testFile} for {$controllerName}@{$method}.");
            }

            $exposure = ApiEndpointSecurityMatrix::exposure($uri);
            $boundary = ApiEndpointSecurityMatrix::boundaryTest($exposure);
            $this->assertFileExists(base_path('tests/Feature/'.$boundary), "Missing boundary test {$boundary} for {$uri}.");
            $middleware = app('router')->gatherRouteMiddleware($route);
            if (str_starts_with($uri, 'api/platform/')) {
                $this->assertNotContains(ResolveTenantContext::class, $middleware, "Platform route {$uri} must use the global-admin guard, not tenant resolution.");
            } elseif ($exposure === 'authenticated_active_tenant_and_controller_authorization') {
                $this->assertContains(ResolveTenantContext::class, $middleware, "Tenant-bound route {$uri} must resolve an active tenant.");
            }
            if (in_array($exposure, ['public_auth_or_registration_challenge', 'public_readonly_catalog', 'public_demo_accounts_no_sensitive_data', 'public_capability_token', 'signed_exam_media_capability', 'provider_webhook_secret_and_tenant_binding', 'provider_callback_signature_and_payment_binding', 'authenticated_account_scope_without_tenant'], true)) {
                $hasThrottle = collect($middleware)->contains(fn (string $entry) => str_starts_with($entry, ThrottleRequests::class));
                $this->assertTrue($hasThrottle, "Public, account-security, webhook, and callback route {$uri} must be throttled.");
            }
            if (! in_array($exposure, ['public_auth_or_registration_challenge', 'public_readonly_catalog', 'public_demo_accounts_no_sensitive_data', 'public_capability_token', 'signed_exam_media_capability', 'provider_webhook_secret_and_tenant_binding', 'provider_callback_signature_and_payment_binding'], true)) {
                $this->assertContains(RequireActiveAccount::class, $middleware, "Authenticated API route {$uri} must re-check account status.");
            }
            $actions[$action] = true;
            $boundaryTypes[$exposure] = true;
            $checked++;
        }
        $this->assertGreaterThanOrEqual(150, $checked, 'API route inventory appears incomplete; review route registration and update this guard.');
        $this->assertGreaterThanOrEqual(20, count($actions), 'Controller action inventory appears incomplete.');
        $this->assertContains('provider_webhook_secret_and_tenant_binding', array_keys($boundaryTypes));
        $this->assertContains('provider_callback_signature_and_payment_binding', array_keys($boundaryTypes));
        $this->assertContains('authenticated_active_tenant_and_controller_authorization', array_keys($boundaryTypes));
    }
}
