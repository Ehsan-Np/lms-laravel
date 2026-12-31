<?php

namespace App\Http\Middleware;

use App\Services\InstallerService;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Response;

class RedirectUninstalledToInstaller
{
    public function __construct(private readonly InstallerService $installer) {}

    public function handle(Request $request, Closure $next): Response
    {
        $installed = $request->attributes->get('installer.is_installed');
        if (! is_bool($installed)) {
            $installed = $this->installer->isInstalled();
        }

        if (! $installed) {
            $basePath = $request->getBaseUrl();
            $scriptName = (string) $request->server('SCRIPT_NAME', '');
            if ($basePath === '' && preg_match('#\A(.+)/index\.php\z#', $scriptName, $matches) === 1) {
                $basePath = $matches[1];
            }

            return new RedirectResponse(rtrim($basePath, '/').'/install', 302, [
                'Cache-Control' => 'no-store, private',
                'Referrer-Policy' => 'no-referrer',
            ]);
        }

        return $next($request);
    }
}
