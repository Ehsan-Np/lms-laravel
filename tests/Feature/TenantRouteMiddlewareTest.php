<?php

namespace Tests\Feature;

use App\Http\Middleware\RequireActiveAccount;
use App\Http\Middleware\RequireEnabledModule;
use App\Http\Middleware\RequirePasswordChange;
use App\Http\Middleware\ResolveTenantContext;
use Illuminate\Auth\Middleware\Authenticate;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Routing\Middleware\ValidateSignature;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

class TenantRouteMiddlewareTest extends TestCase
{
    use RefreshDatabase;

    public function test_every_private_api_route_uses_authentication_active_account_and_expected_context_middleware(): void
    {
        $public = [
            'api/auth/login',
            'api/auth/otp/request',
            'api/auth/otp/verify',
            'api/auth/otp/select-account',
            'api/auth/password/reset',
            'api/registrations/family',
            'api/auth/guardian/claim',
            'api/public/font-theme',
            'api/public/customization',
            'api/public/demo-accounts',
        ];

        $checked = 0;
        foreach (Route::getRoutes() as $route) {
            $uri = $route->uri();
            if (! str_starts_with($uri, 'api/')) {
                continue;
            }

            $middleware = app('router')->gatherRouteMiddleware($route);
            $methods = $route->methods();
            $isPublicExam = str_starts_with($uri, 'api/public/exams/')
                || str_starts_with($uri, 'api/public/exam-attempts/');
            $isSignedExamMedia = $uri === 'api/exam-question-assets/{asset}' && in_array('GET', $methods, true);
            $isWebhook = preg_match('#^api/bots/webhook/[^/]+/[^/]+$#', $uri) === 1;
            $isPaymentCallback = preg_match('#^api/payments/[^/]+/[^/]+/callback$#', $uri) === 1
                && (in_array('GET', $methods, true) || in_array('POST', $methods, true));
            $isAccountSecurityRoute = in_array($uri, [
                'api/auth/phone/change/request',
                'api/auth/phone/change/confirm',
            ], true);

            if ($isAccountSecurityRoute) {
                $hasAuthentication = collect($middleware)->contains(fn (string $item) => str_starts_with($item, Authenticate::class));
                $this->assertTrue($hasAuthentication, "Account security route {$uri} must require authentication.");
                $this->assertContains(RequireActiveAccount::class, $middleware, "Account security route {$uri} must re-check account status.");
                $this->assertContains(RequirePasswordChange::class, $middleware, "Account security route {$uri} must enforce mandatory password rotation.");
                $this->assertNotContains(ResolveTenantContext::class, $middleware, "Self-service account security route {$uri} must not depend on a selected organization.");
                $this->assertTrue(collect($middleware)->contains(fn (string $item) => str_starts_with($item, ThrottleRequests::class)), "Account security route {$uri} must be rate-limited.");
                $checked++;

                continue;
            }

            if (in_array($uri, $public, true) || $isPublicExam || $isWebhook || $isPaymentCallback || $isSignedExamMedia) {
                $hasAuthentication = collect($middleware)->contains(fn (string $item) => str_starts_with($item, Authenticate::class));
                $this->assertFalse($hasAuthentication, "Public route {$uri} unexpectedly requires an authenticated session.");
                $this->assertNotContains(ResolveTenantContext::class, $middleware, "Public route {$uri} unexpectedly requires tenant context.");
                $this->assertTrue(collect($middleware)->contains(fn (string $item) => str_starts_with($item, ThrottleRequests::class)), "Public route {$uri} must have rate limiting.");
                if ($isSignedExamMedia) {
                    $this->assertTrue(collect($middleware)->contains(fn (string $item) => str_starts_with($item, ValidateSignature::class)), 'Exam media capability links must be signature-validated.');
                    $this->assertTrue(collect($middleware)->contains(fn (string $item) => str_starts_with($item, RequireEnabledModule::class)), 'Exam media must respect the tenant exam module switch.');
                }
                $checked++;

                continue;
            }

            $hasAuthentication = collect($middleware)->contains(fn (string $item) => str_starts_with($item, Authenticate::class));
            $this->assertTrue($hasAuthentication, "Private route {$uri} has no Sanctum authentication.");
            $this->assertContains(RequireActiveAccount::class, $middleware, "Private route {$uri} does not re-check account status.");

            if (str_starts_with($uri, 'api/platform/')) {
                $this->assertNotContains(ResolveTenantContext::class, $middleware, "Platform route {$uri} must not depend on tenant context.");
                $this->assertContains(RequirePasswordChange::class, $middleware, "Platform route {$uri} must enforce password-change policy.");
            } else {
                $this->assertContains(ResolveTenantContext::class, $middleware, "Private tenant route {$uri} has no tenant resolver.");
            }

            $checked++;
        }

        $this->assertGreaterThan(100, $checked, 'Route middleware audit did not inspect the full API surface.');
    }
}
