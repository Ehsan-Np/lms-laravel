<?php

namespace App\Services;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use Throwable;
use ZipArchive;

class WebUpdater
{
    private const MANIFEST = 'schoolyar-release.json';

    private string $root;

    private string $dataRoot;

    public function __construct(?string $root = null, ?string $dataRoot = null)
    {
        $this->root = rtrim($root ?? base_path(), DIRECTORY_SEPARATOR);
        $this->dataRoot = $dataRoot ?? storage_path('app/updater');
    }

    public function status(): array
    {
        $this->ensureDirectory($this->dataRoot);
        $state = $this->readState();

        return [
            'current_version' => $this->currentVersion(),
            'prepared' => isset($state['package_path']) && is_file($state['package_path']),
            'release_version' => $state['version'] ?? null,
            'sha256' => $state['sha256'] ?? null,
            'package_bytes' => $state['bytes'] ?? null,
            'file_count' => $state['file_count'] ?? null,
            'last_update_at' => $state['last_update_at'] ?? null,
            'last_update_version' => $state['last_update_version'] ?? null,
            'backup_path' => $state['backup_path'] ?? null,
            'writable' => $this->isUpdateAreaWritable(),
            'max_upload_bytes' => (int) config('updater.max_package_bytes', 314572800),
            'effective_upload_bytes' => min((int) config('updater.max_package_bytes', 314572800), $this->iniSizeBytes((string) ini_get('upload_max_filesize')), $this->iniSizeBytes((string) ini_get('post_max_size'))),
            'max_execution_time' => (int) ini_get('max_execution_time'),
            'allowed_download_hosts' => array_values(config('updater.allowed_hosts', [])),
        ];
    }

    public function prepareUpload(UploadedFile $file): array
    {
        if (! $file->isValid() || strtolower($file->getClientOriginalExtension()) !== 'zip') {
            throw new RuntimeException('فایل به‌روزرسانی باید یک ZIP معتبر باشد.');
        }
        if ($file->getSize() > (int) config('updater.max_package_bytes', 314572800)) {
            throw new RuntimeException('حجم بسته از سقف مجاز میزبان بیشتر است.');
        }
        $this->assertCanUpdate();
        $this->ensureDirectory($this->dataRoot.'/packages');
        $path = $this->dataRoot.'/packages/'.bin2hex(random_bytes(16)).'.zip';
        if (! copy($file->getRealPath(), $path)) {
            throw new RuntimeException('بسته در فضای خصوصی موقت ذخیره نشد؛ مجوز نوشتن storage/app را بررسی کنید.');
        }
        @chmod($path, 0600);

        return $this->validateAndPrepare($path, 'upload');
    }

    public function prepareDownload(string $url): array
    {
        $this->assertCanUpdate();
        $parts = parse_url($url);
        if (! is_array($parts) || strtolower((string) ($parts['scheme'] ?? '')) !== 'https'
            || empty($parts['host']) || isset($parts['user']) || isset($parts['pass'])
            || (isset($parts['port']) && (int) $parts['port'] !== 443)) {
            throw new RuntimeException('لینک بسته باید HTTPS معتبر، بدون نام‌کاربری/گذرواژه و روی پورت استاندارد باشد.');
        }
        $host = strtolower(rtrim((string) $parts['host'], '.'));
        if (filter_var(trim($host, '[]'), FILTER_VALIDATE_IP)) {
            throw new RuntimeException('برای دانلود از نام دامنهٔ عمومی استفاده کنید، نه IP مستقیم.');
        }
        $publicAddresses = $this->assertPublicDownloadHost($host);
        $this->ensureDirectory($this->dataRoot.'/packages');
        $path = $this->dataRoot.'/packages/'.bin2hex(random_bytes(16)).'.zip';
        try {
            $response = Http::withOptions([
                'allow_redirects' => false,
                'connect_timeout' => 10,
                'timeout' => 180,
                'sink' => $path,
                'verify' => true,
                'curl' => [CURLOPT_RESOLVE => array_map(
                    fn (string $address): string => trim($host, '[]').':443:'.(str_contains($address, ':') ? '['.$address.']' : $address),
                    $publicAddresses,
                )],
            ])->withHeaders(['Accept' => 'application/zip, application/octet-stream'])->get($url);
            if (! $response->successful()) {
                @unlink($path);
                throw new RuntimeException('دریافت بسته موفق نبود؛ کد پاسخ '.$response->status().'. تغییرمسیر خودکار پذیرفته نمی‌شود.');
            }
        } catch (ConnectionException) {
            @unlink($path);
            throw new RuntimeException('ارتباط امن با میزبان بسته برقرار نشد.');
        } catch (Throwable $error) {
            @unlink($path);
            if ($error instanceof RuntimeException) {
                throw $error;
            }
            throw new RuntimeException('دریافت بسته ناموفق بود؛ نشانی و دسترسی سرور را بررسی کنید.');
        }
        @chmod($path, 0600);
        if (! is_file($path) || filesize($path) > (int) config('updater.max_package_bytes', 314572800)) {
            @unlink($path);
            throw new RuntimeException('حجم بسته دانلودشده از سقف مجاز بیشتر است یا فایل کامل دریافت نشده است.');
        }

        return $this->validateAndPrepare($path, 'https://'.$host);
    }

    public function apply(string $confirmedSha256, bool $backupConfirmed): array
    {
        $this->assertCanUpdate();
        if (! $backupConfirmed) {
            throw new RuntimeException('پیش از ادامه، وجود نسخهٔ پشتیبان قابل‌بازیابی از پایگاه‌داده و فایل‌های خصوصی را تأیید کنید.');
        }
        $state = $this->readState();
        if (empty($state['package_path']) || ! is_file($state['package_path']) || empty($state['stage_path']) || ! is_dir($state['stage_path'])) {
            throw new RuntimeException('بستهٔ معتبر و آماده‌ای برای نصب وجود ندارد؛ ابتدا فایل یا لینک را بررسی کنید.');
        }
        $preparedStage = (string) $state['stage_path'];
        $preparedArchive = (string) $state['package_path'];
        if (! is_string($confirmedSha256) || ! hash_equals((string) $state['sha256'], strtolower($confirmedSha256))) {
            throw new RuntimeException('اثر انگشت بسته با بستهٔ بررسی‌شده یکسان نیست.');
        }
        if (version_compare((string) $state['version'], $this->currentVersion(), '<=')) {
            throw new RuntimeException('نسخهٔ انتخابی جدیدتر از نسخهٔ جاری نیست؛ نصب تکراری یا downgrade پذیرفته نمی‌شود.');
        }

        $lockPath = $this->dataRoot.'/update.lock';
        $lock = fopen($lockPath, 'c');
        if ($lock === false || ! flock($lock, LOCK_EX | LOCK_NB)) {
            if (is_resource($lock)) {
                fclose($lock);
            }
            throw new RuntimeException('به‌روزرسانی دیگری در حال اجراست.');
        }

        $backupPath = $this->dataRoot.'/backups/'.gmdate('Ymd-His').'-'.bin2hex(random_bytes(4));
        $backedUp = [];
        $newFileCandidates = [];
        $created = [];
        $maintenance = false;
        try {
            $this->ensureDirectory($backupPath);
            $files = $state['files'];
            foreach ($files as $relative => $sha256) {
                if ($this->isPreservedPath($relative)) {
                    continue;
                }
                $target = $this->safeTarget($relative);
                if (is_link($target)) {
                    throw new RuntimeException('مسیر مقصد دارای symbolic link است؛ برای جلوگیری از خروج از پوشهٔ برنامه، به‌روزرسانی متوقف شد.');
                }
                if (is_file($target)) {
                    $saved = $backupPath.'/'.$relative;
                    $this->ensureDirectory(dirname($saved));
                    if (! copy($target, $saved)) {
                        throw new RuntimeException('تهیهٔ نسخهٔ پشتیبان فایل‌های برنامه ناموفق بود.');
                    }
                    $backedUp[$relative] = true;
                } else {
                    $newFileCandidates[$relative] = true;
                }
            }
            file_put_contents($backupPath.'/backup-index.json', json_encode([
                'version' => $this->currentVersion(),
                'files' => array_keys($backedUp),
                'new_files' => array_keys($newFileCandidates),
                'created_at' => now()->toIso8601String(),
            ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR), LOCK_EX);
            @chmod($backupPath.'/backup-index.json', 0600);

            $down = Artisan::call('down', ['--retry' => 120, '--refresh' => 15, '--no-interaction' => true]);
            if ($down !== 0) {
                throw new RuntimeException('فعال‌سازی حالت نگه‌داری ناموفق بود؛ هیچ فایل برنامه جایگزین نشد.');
            }
            $maintenance = true;

            foreach ($files as $relative => $sha256) {
                if ($this->isPreservedPath($relative)) {
                    continue;
                }
                $source = $state['stage_path'].'/'.$relative;
                $target = $this->safeTarget($relative);
                $this->ensureDirectory(dirname($target));
                $temporary = $target.'.updating-'.bin2hex(random_bytes(4));
                if (! copy($source, $temporary)) {
                    throw new RuntimeException('کپی فایل release ناموفق بود: '.$relative);
                }
                @chmod($temporary, (fileperms($source) & 0777) ?: 0644);
                if (! rename($temporary, $target)) {
                    @unlink($temporary);
                    throw new RuntimeException('جایگزینی فایل release ناموفق بود: '.$relative);
                }
                if (isset($newFileCandidates[$relative])) {
                    $created[$relative] = true;
                }
            }

            @unlink($this->root.'/public/hot');
            $this->clearFrameworkCaches();
            $migrationExit = Artisan::call('migrate', ['--force' => true, '--no-interaction' => true, '--no-ansi' => true]);
            if ($migrationExit !== 0) {
                throw new RuntimeException('migration نسخهٔ جدید با موفقیت پایان نیافت.');
            }
            try {
                Artisan::call('optimize:clear', ['--no-interaction' => true, '--no-ansi' => true]);
            } catch (Throwable) {
                $this->clearFrameworkCaches();
            }
            $discoveryExit = Artisan::call('package:discover', ['--no-interaction' => true, '--no-ansi' => true]);
            if ($discoveryExit !== 0) {
                throw new RuntimeException('بازسازی manifest بسته‌های Laravel پس از به‌روزرسانی ناموفق بود.');
            }
            Artisan::call('up');
            $maintenance = false;

            $state['last_update_at'] = now()->toIso8601String();
            $state['last_update_version'] = $state['version'];
            $state['backup_path'] = $backupPath;
            $state['package_path'] = null;
            $state['stage_path'] = null;
            $this->writeState($state);
            $this->removeTree($preparedStage);
            @unlink($preparedArchive);

            return ['version' => $state['last_update_version'], 'backup_path' => $backupPath];
        } catch (Throwable $error) {
            foreach (array_keys($created) as $relative) {
                $target = $this->safeTarget($relative);
                if (is_file($target) && ! is_link($target)) {
                    @unlink($target);
                }
            }
            foreach (array_keys($backedUp) as $relative) {
                $target = $this->safeTarget($relative);
                $saved = $backupPath.'/'.$relative;
                if (is_file($saved) && ! is_link($target)) {
                    $this->ensureDirectory(dirname($target));
                    @copy($saved, $target);
                }
            }
            $this->clearFrameworkCaches();
            if ($maintenance) {
                try {
                    Artisan::call('up');
                } catch (Throwable) {
                    // Keep the original failure in the report; operators can run `php artisan up`.
                }
            }
            $state['last_update_error_at'] = now()->toIso8601String();
            $state['last_update_error_class'] = get_class($error);
            $state['backup_path'] = $backupPath;
            $this->writeState($state);
            throw new RuntimeException('به‌روزرسانی کامل نشد و بازگردانی فایل‌های قبلی تلاش شد. اگر migration آغاز شده باشد، schema پایگاه‌داده forward-only است؛ نسخهٔ پشتیبان را بررسی کنید. شناسهٔ خطا: '.substr(hash('sha256', $error->getMessage()), 0, 12));
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    private function validateAndPrepare(string $archivePath, string $source): array
    {
        try {
            $size = filesize($archivePath);
            if ($size === false || $size <= 0 || $size > (int) config('updater.max_package_bytes', 314572800)) {
                throw new RuntimeException('بسته خالی است یا از سقف حجم مجاز بزرگ‌تر است.');
            }
            $zip = new ZipArchive;
            if ($zip->open($archivePath) !== true) {
                throw new RuntimeException('فایل ZIP باز نمی‌شود یا خراب است.');
            }
            try {
                if ($zip->numFiles < 2 || $zip->numFiles > (int) config('updater.max_files', 30000)) {
                    throw new RuntimeException('تعداد فایل‌های بسته خارج از محدودهٔ مجاز است.');
                }
                $manifestText = $zip->getFromName(self::MANIFEST);
                if (! is_string($manifestText) || strlen($manifestText) > 2_000_000) {
                    throw new RuntimeException('فایل schoolyar-release.json در ریشهٔ بسته پیدا نشد یا بیش از حد بزرگ است.');
                }
                $manifest = json_decode($manifestText, true, 64, JSON_THROW_ON_ERROR);
                if (! is_array($manifest) || ($manifest['product'] ?? null) !== 'schoolyar-lms' || (int) ($manifest['package_format'] ?? 0) !== 1) {
                    throw new RuntimeException('قالب بسته یا شناسهٔ محصول معتبر نیست.');
                }
                $version = (string) ($manifest['version'] ?? '');
                if (! preg_match('/\A[0-9A-Za-z][0-9A-Za-z._+-]{0,79}\z/', $version)) {
                    throw new RuntimeException('شمارهٔ نسخه در manifest معتبر نیست.');
                }
                $files = $manifest['files'] ?? null;
                if (! is_array($files) || count($files) < 5) {
                    throw new RuntimeException('فهرست فایل‌های release کامل نیست.');
                }
                foreach (['artisan', 'bootstrap/app.php', 'bootstrap/cache/packages.php', 'bootstrap/cache/services.php', 'composer.json', 'vendor/autoload.php', 'public/build/manifest.json'] as $required) {
                    if (! isset($files[$required])) {
                        throw new RuntimeException('release کامل نیست؛ فایل ضروری موجود نیست: '.$required);
                    }
                }
                $expectedNames = [self::MANIFEST => true];
                foreach ($files as $relative => $expectedHash) {
                    if (! is_string($relative) || ! $this->isSafeRelativePath($relative) || ! is_string($expectedHash) || ! preg_match('/\A[a-f0-9]{64}\z/i', $expectedHash)) {
                        throw new RuntimeException('فهرست یا checksum فایل‌ها معتبر نیست.');
                    }
                    if ($this->isForbiddenPackagePath($relative) && ! $this->isSafePlaceholder($relative)) {
                        throw new RuntimeException('بسته نباید فایل تنظیمات، cache، داده یا مسیر خصوصی را جایگزین کند.');
                    }
                    $expectedNames[$relative] = true;
                }
                $totalUncompressed = 0;
                $actualFiles = [];
                for ($index = 0; $index < $zip->numFiles; $index++) {
                    $stat = $zip->statIndex($index);
                    $name = $stat['name'] ?? '';
                    if (! is_string($name) || str_ends_with($name, '/')) {
                        continue;
                    }
                    if (! $this->isSafeRelativePath($name)) {
                        throw new RuntimeException('ZIP شامل مسیر نامعتبر یا traversal است.');
                    }
                    if ($zip->getExternalAttributesIndex($index, $opsys, $attributes) && (($attributes >> 16) & 0170000) === 0120000) {
                        throw new RuntimeException('symbolic link در بستهٔ به‌روزرسانی مجاز نیست.');
                    }
                    if (! isset($expectedNames[$name])) {
                        if ($this->isSafePlaceholder($name)) {
                            $expectedNames[$name] = true;
                        } else {
                            throw new RuntimeException('فایل خارج از manifest در بسته وجود دارد: '.$name);
                        }
                    }
                    if (isset($actualFiles[$name])) {
                        throw new RuntimeException('نام فایل تکراری در ZIP وجود دارد.');
                    }
                    $actualFiles[$name] = true;
                    $totalUncompressed += (int) ($stat['size'] ?? 0);
                    if ($totalUncompressed > (int) config('updater.max_uncompressed_bytes', 700000000)) {
                        throw new RuntimeException('حجم بازشدهٔ بسته از حد ایمن بیشتر است.');
                    }
                }
                if (count($actualFiles) !== count($expectedNames)) {
                    throw new RuntimeException('فهرست فایل‌های ZIP با manifest تطبیق ندارد.');
                }

                $stagePath = $this->dataRoot.'/staging/'.bin2hex(random_bytes(12));
                $this->ensureDirectory($stagePath);
                foreach ($files as $relative => $expectedHash) {
                    $input = $zip->getStream($relative);
                    if ($input === false) {
                        throw new RuntimeException('فایل manifest شده در ZIP موجود نیست: '.$relative);
                    }
                    $destination = $stagePath.'/'.$relative;
                    $this->ensureDirectory(dirname($destination));
                    $output = fopen($destination, 'xb');
                    if ($output === false) {
                        fclose($input);
                        throw new RuntimeException('ساخت فایل staging ناموفق بود.');
                    }
                    $context = hash_init('sha256');
                    while (! feof($input)) {
                        $chunk = fread($input, 1024 * 1024);
                        if ($chunk === false) {
                            fclose($input);
                            fclose($output);
                            throw new RuntimeException('خواندن فایل ZIP ناموفق بود.');
                        }
                        hash_update($context, $chunk);
                        if ($chunk !== '' && fwrite($output, $chunk) !== strlen($chunk)) {
                            fclose($input);
                            fclose($output);
                            throw new RuntimeException('نوشتن فایل staging ناموفق بود.');
                        }
                    }
                    fclose($input);
                    fclose($output);
                    if (! hash_equals(strtolower($expectedHash), hash_final($context))) {
                        throw new RuntimeException('checksum یکی از فایل‌های release درست نیست: '.$relative);
                    }
                    @chmod($destination, 0644);
                }
                $zip->close();
            } catch (Throwable $error) {
                $zip->close();
                throw $error;
            }
            $sha256 = hash_file('sha256', $archivePath);
            $state = $this->readState();
            if (! empty($state['package_path']) && $state['package_path'] !== $archivePath) {
                @unlink((string) $state['package_path']);
                $this->removeTree((string) ($state['stage_path'] ?? ''));
            }
            $state = array_merge($state, [
                'package_path' => $archivePath,
                'stage_path' => $stagePath,
                'sha256' => $sha256,
                'version' => $version,
                'bytes' => $size,
                'file_count' => count($files),
                'files' => $files,
                'source' => $source,
                'prepared_at' => now()->toIso8601String(),
            ]);
            $this->writeState($state);

            return ['version' => $version, 'sha256' => $sha256, 'bytes' => $size, 'file_count' => count($files)];
        } catch (Throwable $error) {
            @unlink($archivePath);
            if ($error instanceof RuntimeException) {
                throw $error;
            }
            throw new RuntimeException('بسته بررسی نشد؛ فایل ناقص یا manifest نامعتبر است.');
        }
    }

    private function assertCanUpdate(): void
    {
        if (! app(InstallerService::class)->isInstalled()) {
            throw new RuntimeException('به‌روزرسانی فقط پس از نصب کامل برنامه مجاز است.');
        }
        if (! $this->isUpdateAreaWritable()) {
            throw new RuntimeException('PHP اجازهٔ نوشتن در پوشه‌های لازم برای backup و جایگزینی فایل‌ها را ندارد.');
        }
    }

    private function iniSizeBytes(string $value): int
    {
        $value = trim($value);
        if ($value === '' || $value === '-1') {
            return PHP_INT_MAX;
        }
        if (! preg_match('/\A([0-9]+(?:\.[0-9]+)?)\s*([KMG]?)B?\z/i', $value, $matches)) {
            return PHP_INT_MAX;
        }
        $factor = match (strtoupper($matches[2] ?? '')) {
            'G' => 1024 ** 3,
            'M' => 1024 ** 2,
            'K' => 1024,
            default => 1,
        };

        return (int) ((float) $matches[1] * $factor);
    }

    private function isUpdateAreaWritable(): bool
    {
        foreach ([$this->root.'/app', $this->root.'/bootstrap/cache', $this->root.'/config', $this->root.'/database', $this->root.'/public', $this->root.'/resources', $this->root.'/routes', $this->root.'/vendor'] as $path) {
            if (! is_dir($path) || ! is_writable($path) || is_link($path)) {
                return false;
            }
        }
        $writeDirectory = dirname($this->dataRoot);
        while (! is_dir($writeDirectory) && dirname($writeDirectory) !== $writeDirectory) {
            $writeDirectory = dirname($writeDirectory);
        }

        return is_dir($writeDirectory) && is_writable($writeDirectory) && ! is_link($writeDirectory);
    }

    /** @return list<string> resolved public IPs, pinned into the download request */
    private function assertPublicDownloadHost(string $host): array
    {
        $host = trim($host, '[]');
        if ($host === 'localhost' || str_ends_with($host, '.localhost') || str_ends_with($host, '.local')) {
            throw new RuntimeException('نشانی‌های محلی یا شبکهٔ خصوصی برای دانلود پذیرفته نمی‌شوند.');
        }
        $allowed = array_map(static fn ($entry) => strtolower(trim((string) $entry)), config('updater.allowed_hosts', []));
        if ($allowed !== [] && ! in_array($host, $allowed, true)) {
            throw new RuntimeException('دامنهٔ لینک در فهرست UPDATE_ALLOWED_HOSTS میزبان نیست.');
        }
        $addresses = filter_var($host, FILTER_VALIDATE_IP) ? [$host] : [];
        if ($addresses === []) {
            foreach (dns_get_record($host, DNS_A | DNS_AAAA) ?: [] as $record) {
                if (! empty($record['ip'])) {
                    $addresses[] = $record['ip'];
                } elseif (! empty($record['ipv6'])) {
                    $addresses[] = $record['ipv6'];
                }
            }
        }
        if ($addresses === []) {
            throw new RuntimeException('دامنهٔ لینک به نشانی عمومی قابل‌اعتماد resolve نشد.');
        }
        foreach (array_unique($addresses) as $address) {
            if (! filter_var($address, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) {
                throw new RuntimeException('لینک به نشانی شبکهٔ خصوصی یا رزروشده resolve می‌شود و پذیرفته نیست.');
            }
        }

        return array_values(array_unique($addresses));
    }

    private function isSafeRelativePath(string $path): bool
    {
        return $path !== '' && ! str_starts_with($path, '/') && ! str_contains($path, '\\') && ! str_contains($path, chr(0))
            && ! preg_match('/\A[A-Za-z]:/', $path)
            && ! in_array('.', explode('/', $path), true) && ! in_array('..', explode('/', $path), true);
    }

    private function isForbiddenPackagePath(string $path): bool
    {
        $packageMetadata = in_array($path, ['bootstrap/cache/packages.php', 'bootstrap/cache/services.php'], true);

        return $path === '.env' || (str_starts_with($path, '.env.') && $path !== '.env.example') || str_starts_with($path, '.git/')
            || str_starts_with($path, 'secrets/') || str_starts_with($path, 'storage/')
            || (str_starts_with($path, 'bootstrap/cache/') && ! $packageMetadata)
            || $path === 'public/hot' || $path === 'public/storage'
            || preg_match('/\.(?:sqlite3?|db|sql|log|pem|key|p12|pfx|age)$/i', $path) === 1;
    }

    private function isSafePlaceholder(string $path): bool
    {
        return (str_starts_with($path, 'storage/') && str_ends_with($path, '/.gitkeep'))
            || in_array($path, ['bootstrap/cache/.gitkeep', 'bootstrap/cache/.gitignore'], true);
    }

    private function isPreservedPath(string $path): bool
    {
        $packageMetadata = in_array($path, ['bootstrap/cache/packages.php', 'bootstrap/cache/services.php'], true);

        return str_starts_with($path, 'storage/')
            || (str_starts_with($path, 'bootstrap/cache/') && ! $packageMetadata)
            || $path === 'public/hot' || $path === 'public/storage';
    }

    private function safeTarget(string $relative): string
    {
        if (! $this->isSafeRelativePath($relative)) {
            throw new RuntimeException('مسیر فایل خارج از پوشهٔ برنامه است.');
        }
        $target = $this->root.'/'.$relative;
        $parent = dirname($target);
        $current = $this->root;
        foreach (explode('/', substr($parent, strlen($this->root) + 1)) as $segment) {
            if ($segment === '' || $segment === '.') {
                continue;
            }
            $current .= '/'.$segment;
            if (is_link($current)) {
                throw new RuntimeException('symbolic link در مسیر مقصد پذیرفته نیست.');
            }
        }

        return $target;
    }

    private function clearFrameworkCaches(): void
    {
        foreach (glob($this->root.'/bootstrap/cache/*.php') ?: [] as $cache) {
            if (in_array(basename($cache), ['packages.php', 'services.php'], true)) {
                continue;
            }
            if (is_file($cache) && ! is_link($cache)) {
                @unlink($cache);
            }
        }
        @unlink($this->root.'/public/hot');
        if (function_exists('opcache_reset')) {
            @opcache_reset();
        }
    }

    private function currentVersion(): string
    {
        $state = $this->readState();

        return (string) ($state['last_update_version'] ?? config('app.version', 'unversioned'));
    }

    private function statePath(): string
    {
        return $this->dataRoot.'/status.json';
    }

    private function readState(): array
    {
        $path = $this->statePath();
        if (! is_file($path) || is_link($path)) {
            return [];
        }
        $state = json_decode((string) file_get_contents($path), true);

        return is_array($state) ? $state : [];
    }

    private function writeState(array $state): void
    {
        $this->ensureDirectory($this->dataRoot);
        $temporary = $this->statePath().'.tmp';
        file_put_contents($temporary, json_encode($state, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR), LOCK_EX);
        @chmod($temporary, 0600);
        rename($temporary, $this->statePath());
        @chmod($this->statePath(), 0600);
    }

    private function ensureDirectory(string $path): void
    {
        if (is_link($path)) {
            throw new RuntimeException('پوشهٔ staging/backup نباید symbolic link باشد.');
        }
        if (! is_dir($path) && ! @mkdir($path, 0700, true) && ! is_dir($path)) {
            throw new RuntimeException('ساخت پوشهٔ موقت خصوصی ناموفق بود.');
        }
        if (! is_writable($path)) {
            throw new RuntimeException('پوشهٔ موقت updater برای PHP قابل‌نوشتن نیست.');
        }
    }

    private function removeTree(string $path): void
    {
        if ($path === '' || ! str_starts_with($path, $this->dataRoot.'/') || is_link($path) || ! is_dir($path)) {
            return;
        }
        foreach (new \FilesystemIterator($path, \FilesystemIterator::SKIP_DOTS) as $entry) {
            $entryPath = $entry->getPathname();
            if ($entry->isDir() && ! $entry->isLink()) {
                $this->removeTree($entryPath);
            } else {
                @unlink($entryPath);
            }
        }
        @rmdir($path);
    }
}
