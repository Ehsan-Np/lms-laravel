<?php

namespace App\Http\Middleware;

use App\Services\InstallerService;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Keeps installer routes independent of MySQL and lets public HTML shells render during
 * a database-session outage. API requests retain their configured session driver.
 *
 * This global guard also protects old cached routes that may still include StartSession
 * after a package has replaced the route definitions.
 */
class UseFileSessionsForInstaller
{
    public function __construct(private readonly InstallerService $installer) {}

    public function handle(Request $request, Closure $next): Response
    {
        $originalDriver = config('session.driver');
        $temporarySessionOverride = false;
        $removeSessionCookie = false;

        if ($request->is('install', 'install/*')) {
            // Installer CSRF is handled by a path-scoped double-submit cookie, not Laravel sessions.
            config(['session.driver' => 'file']);
            $temporarySessionOverride = true;
        } elseif ($this->isPublicPageRequest($request)) {
            // The SPA shell uses bearer-token API auth and does not need a database session.
            // Decide whether to redirect before the Router can start its web-group session.
            if (! $request->is('ready')) {
                $installed = $this->installer->isInstalled();
                $request->attributes->set('installer.is_installed', $installed);
                $removeSessionCookie = ! $installed;
            }

            // Applies to installed pages too: a down MySQL server must not turn static HTML into 500.
            config(['session.driver' => 'file']);
            $temporarySessionOverride = true;
        }

        try {
            $response = $next($request);

            if ($removeSessionCookie) {
                $response->headers->removeCookie(
                    (string) config('session.cookie'),
                    (string) config('session.path', '/'),
                    config('session.domain'),
                );
            }

            return $response;
        } finally {
            if ($temporarySessionOverride) {
                config(['session.driver' => $originalDriver]);
                if (app()->bound('session')) {
                    app('session')->forgetDrivers();
                }
                app()->forgetInstance('session.store');
            }
        }
    }

    private function isPublicPageRequest(Request $request): bool
    {
        if (! $request->isMethod('GET') && ! $request->isMethod('HEAD')) {
            return false;
        }

        $path = trim($request->path(), '/');
        if ($path === 'ready') {
            return true;
        }

        // API, health-framework, generated assets and installer routes have distinct behavior.
        return preg_match('/\A(?:api|up|build|storage|install)(?:\/|\z)/i', $path) !== 1;
    }
}
