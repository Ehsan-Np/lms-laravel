<?php

use App\Http\Middleware\InstallerCsrf;
use App\Http\Middleware\InstallerRateLimit;
use App\Http\Middleware\PreventApiResponseCaching;
use App\Http\Middleware\RequireActiveAccount;
use App\Http\Middleware\RequireEnabledModule;
use App\Http\Middleware\RejectTwelveHourClockInput;
use App\Http\Middleware\RequireParentBotActivation;
use App\Http\Middleware\RequirePasswordChange;
use App\Http\Middleware\ResolveTenantContext;
use App\Http\Middleware\UseFileSessionsForInstaller;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
        then: function (): void {
            Route::middleware([
                InstallerRateLimit::class,
                InstallerCsrf::class,
            ])->group(__DIR__.'/../routes/installer.php');
        },
    )
    ->withCommands()
    ->withMiddleware(function (Middleware $middleware): void {
        // Must run before routing and StartSession: installer pages must not depend on MySQL,
        // even if a stale route cache still assigns them to the web middleware group.
        $middleware->prepend(UseFileSessionsForInstaller::class);
        // InstallerCsrf provides a double-submit cookie without a Laravel session, so the
        // session-backed web CSRF middleware must not add a second incompatible token check.
        $middleware->validateCsrfTokens(except: ['install', 'install/*']);
        $middleware->statefulApi();
        // This callback runs before Laravel's config repository is bound. Docker injects this
        // setting as a process environment variable; never trust forwarded headers by default.
        $trustedProxyValue = getenv('TRUSTED_PROXIES') ?: ($_ENV['TRUSTED_PROXIES'] ?? '');
        $trustedProxies = array_values(array_filter(array_map('trim', explode(',', (string) $trustedProxyValue))));
        if ($trustedProxies !== []) {
            $middleware->trustProxies(at: $trustedProxies);
        }
        $middleware->appendToGroup('api', [PreventApiResponseCaching::class, RejectTwelveHourClockInput::class]);
        $middleware->alias([
            'tenant' => ResolveTenantContext::class,
            'account.active' => RequireActiveAccount::class,
            'password.change.required' => RequirePasswordChange::class,
            'parent.bot.required' => RequireParentBotActivation::class,
            'module.feature' => RequireEnabledModule::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->render(function (Throwable $e, Request $request) {
            if ($request->is('api/*') && ! $request->expectsJson()) {
                return response()->json(['message' => $e instanceof HttpExceptionInterface ? $e->getMessage() : 'درخواست با خطا مواجه شد.'], $e instanceof HttpExceptionInterface ? $e->getStatusCode() : 500);
            }

            return null;
        });
    })->create();
