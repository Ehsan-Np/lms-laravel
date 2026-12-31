<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Cookie;
use Symfony\Component\HttpFoundation\Response;

class InstallerCsrf
{
    private const COOKIE = 'schoolyar_install_csrf';

    public function handle(Request $request, Closure $next): Response
    {
        $token = $request->cookie(self::COOKIE);
        if (! is_string($token) || ! preg_match('/\A[a-f0-9]{64}\z/', $token)) {
            $token = bin2hex(random_bytes(32));
        }

        if ($request->isMethod('POST')) {
            $submitted = $request->input('_install_csrf');
            if (! is_string($submitted) || ! hash_equals($token, $submitted)) {
                abort(419, 'درخواست نصب منقضی یا نامعتبر است. صفحه را تازه‌سازی و دوباره تلاش کنید.');
            }
        }

        // Keep the matching double-submit token on validation/error responses so the user can retry.
        $tokenForNextPage = $token;

        $request->attributes->set('installer.csrf', $token);
        $response = $next($request);
        $basePath = rtrim($request->getBaseUrl(), '/');
        if (str_ends_with($basePath, '/index.php')) {
            $basePath = substr($basePath, 0, -strlen('/index.php'));
        }
        $cookiePath = ($basePath === '' ? '' : $basePath).'/install';
        $response->headers->setCookie(new Cookie(
            self::COOKIE,
            $tokenForNextPage,
            time() + 3600,
            $cookiePath,
            null,
            $request->isSecure(),
            true,
            false,
            Cookie::SAMESITE_STRICT,
        ));
        $response->headers->set('Cache-Control', 'no-store, private');
        $response->headers->set('X-Robots-Tag', 'noindex, nofollow, noarchive');
        $response->headers->set('Referrer-Policy', 'no-referrer');

        return $response;
    }
}
