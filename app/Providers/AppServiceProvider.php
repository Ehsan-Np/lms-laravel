<?php

namespace App\Providers;

use App\Support\Installer\InstallerBootstrapKey;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $key = (string) config('app.key', '');
        $installed = (bool) config('app.installed', false) || is_file(storage_path('framework/installed.lock'));

        // Application boot must not probe MySQL: the installer has to render before DB config exists.
        if ($key === '' && ! $installed) {
            $keyFile = getenv('APP_KEY_FILE') ?: ($_ENV['APP_KEY_FILE'] ?? '');
            if (is_string($keyFile) && $keyFile !== '' && is_file($keyFile) && is_readable($keyFile)) {
                $externalKey = trim((string) file_get_contents($keyFile));
                if ($externalKey !== '') {
                    config(['app.key' => $externalKey]);

                    return;
                }
            }

            config(['app.key' => app(InstallerBootstrapKey::class)->get()]);
        }
    }

    public function boot(): void
    {
        $logDirectory = storage_path('logs');
        if (! is_dir($logDirectory) && is_dir(storage_path()) && is_writable(storage_path())) {
            @mkdir($logDirectory, 0750, true);
        }
        $logPath = $logDirectory.'/zarincode-log.log';
        $this->migrateLegacyLog($logDirectory.'/laravel.log', $logPath);
        if (! is_file($logPath) && is_dir($logDirectory) && is_writable($logDirectory)) {
            $logHandle = @fopen($logPath, 'x+b');
            if (is_resource($logHandle)) {
                fclose($logHandle);
            }
        }

        RateLimiter::for('auth', fn (Request $request) => Limit::perMinute(10)->by($request->ip()));
        RateLimiter::for('otp', fn (Request $request) => Limit::perMinute(5)->by($request->ip().'|'.(string) $request->input('phone')));
        RateLimiter::for('registrations', fn (Request $request) => Limit::perMinute(3)->by($request->ip()));
        RateLimiter::for('webhooks', fn (Request $request) => Limit::perMinute(120)->by($request->ip()));
        RateLimiter::for('payments', fn (Request $request) => Limit::perMinute(10)->by($request->ip()));
        RateLimiter::for('exam-media', fn (Request $request) => Limit::perMinute(120)->by($request->ip().'|'.(string) $request->route('asset')));
        RateLimiter::for('uploads', fn (Request $request) => [Limit::perMinute(10)->by(($request->user()?->id ?? $request->ip()).'|'.(string) $request->header('X-Organization-ID')), Limit::perHour(60)->by(($request->user()?->id ?? $request->ip()).'|'.(string) $request->header('X-Organization-ID'))]);
        RateLimiter::for('guest-exam-public', fn (Request $request) => Limit::perMinute(120)->by($request->ip()));
        RateLimiter::for('guest-exam-start', fn (Request $request) => Limit::perMinute(60)->by($request->ip().'|'.(string) $request->route('shareToken')));
        RateLimiter::for('guest-exam-session', fn (Request $request) => [Limit::perMinute(120)->by(hash('sha256', (string) $request->header('X-Exam-Attempt-Token', '')).'|'.$request->route('attemptId')), Limit::perMinute(600)->by($request->ip())]);
    }

    private function migrateLegacyLog(string $legacyPath, string $targetPath): void
    {
        if (! is_file($legacyPath) || is_link($legacyPath) || ! is_writable(dirname($legacyPath))) {
            return;
        }

        if (! is_file($targetPath)) {
            if (@rename($legacyPath, $targetPath)) {
                return;
            }
        }

        if (! is_file($targetPath) || is_link($targetPath) || ! is_writable($targetPath)) {
            return;
        }

        $source = @fopen($legacyPath, 'rb');
        $destination = @fopen($targetPath, 'ab');
        if (! is_resource($source) || ! is_resource($destination)) {
            if (is_resource($source)) {
                fclose($source);
            }
            if (is_resource($destination)) {
                fclose($destination);
            }

            return;
        }

        $locked = flock($source, LOCK_SH) && flock($destination, LOCK_EX);
        $copied = false;
        if ($locked) {
            $copied = stream_copy_to_stream($source, $destination) !== false && fflush($destination);
            flock($destination, LOCK_UN);
            flock($source, LOCK_UN);
        }
        fclose($source);
        fclose($destination);

        if ($copied) {
            @unlink($legacyPath);
        }
    }
}
