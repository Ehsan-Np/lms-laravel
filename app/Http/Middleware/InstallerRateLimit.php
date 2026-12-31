<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class InstallerRateLimit
{
    public function handle(Request $request, Closure $next): Response
    {
        $directory = (string) config('app.installer_rate_limit_path', storage_path('framework/installer-rate-limit'));
        if (! is_dir($directory) && is_writable(dirname($directory))) {
            @mkdir($directory, 0700, true);
        }

        if (is_dir($directory) && is_writable($directory)) {
            $path = $directory.'/'.hash('sha256', (string) $request->ip()).'.json';
            $handle = @fopen($path, 'c+');
            if ($handle !== false) {
                try {
                    if (flock($handle, LOCK_EX)) {
                        $raw = stream_get_contents($handle);
                        $state = is_string($raw) ? json_decode($raw, true) : null;
                        $now = time();
                        if (! is_array($state) || ($state['started'] ?? 0) < $now - 60) {
                            $state = ['started' => $now, 'count' => 0];
                        }
                        $state['count'] = (int) ($state['count'] ?? 0) + 1;
                        ftruncate($handle, 0);
                        rewind($handle);
                        fwrite($handle, json_encode($state, JSON_THROW_ON_ERROR));
                        fflush($handle);
                        flock($handle, LOCK_UN);

                        if ($state['count'] > 30) {
                            return response('درخواست‌های نصب بیش از حد مجاز است. یک دقیقه بعد تلاش کنید.', 429)
                                ->header('Retry-After', '60')
                                ->header('Cache-Control', 'no-store');
                        }
                    }
                } finally {
                    fclose($handle);
                }
            }
        }

        return $next($request);
    }
}
