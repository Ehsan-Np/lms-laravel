<?php

use App\Http\Middleware\RedirectUninstalledToInstaller;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Facades\Route;
use Illuminate\View\Middleware\ShareErrorsFromSession;

// These are public, server-rendered shell/health pages, not session-backed forms.
// The React client authenticates API requests with bearer tokens; opening a static page
// must therefore not read the database-backed session table before the UI can load.
$statelessPageMiddleware = [
    StartSession::class,
    ShareErrorsFromSession::class,
    PreventRequestForgery::class,
];

Route::get('/ready', function () {
    try {
        DB::select('select 1');
        $redisConfigured = config('cache.default') === 'redis'
            || config('session.driver') === 'redis'
            || config('queue.default') === 'redis';
        if ($redisConfigured) {
            Redis::connection()->ping();
        }

        return response()->json(['status' => 'ready']);
    } catch (Throwable $error) {
        logger()->warning('Readiness dependency check failed', ['exception' => get_class($error)]);

        return response()->json(['status' => 'unavailable'], 503);
    }
})->middleware('throttle:60,1')->withoutMiddleware($statelessPageMiddleware)->name('readiness');

Route::view('/', 'app')->middleware(RedirectUninstalledToInstaller::class)->withoutMiddleware($statelessPageMiddleware)->name('dashboard');
Route::get('/exams/share/{shareToken}', function () {
    return response()->view('app')->withHeaders(['Cache-Control' => 'no-store, private', 'Referrer-Policy' => 'no-referrer']);
})->where('shareToken', '[A-Za-z0-9_-]{24,128}')->middleware(RedirectUninstalledToInstaller::class)->withoutMiddleware($statelessPageMiddleware)->name('exams.share');
Route::view('/{path}', 'app')->where('path', '^(?!api|up|build|storage|install).*$')->middleware(RedirectUninstalledToInstaller::class)->withoutMiddleware($statelessPageMiddleware)->name('spa');
