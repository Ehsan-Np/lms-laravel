<?php

namespace App\Services;

use App\Models\Organization;
use App\Models\OrganizationMembership;
use App\Models\User;
use App\Support\Installer\EnvironmentFile;
use App\Support\Installer\InstallerBootstrapKey;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

class InstallerService
{
    public function __construct(
        private readonly EnvironmentFile $environmentFile,
        private readonly ?string $installationLockPath = null,
        private readonly ?DemoWorkspaceManager $demoWorkspace = null,
    ) {}

    public function isInstalled(): bool
    {
        if ((bool) config('app.installed') || is_file($this->lockPath())) {
            return true;
        }

        try {
            if (Schema::hasTable('lms_installations') && DB::table('lms_installations')->exists()) {
                return true;
            }
            if (Schema::hasTable('users') && DB::table('users')->exists()) {
                return true;
            }
        } catch (Throwable) {
            return false;
        }

        return false;
    }

    public function lockPath(): string
    {
        return $this->installationLockPath ?? storage_path('framework/installed.lock');
    }

    public function hasPermanentApplicationKey(): bool
    {
        if (trim((string) env('APP_KEY', '')) !== '') {
            return true;
        }

        $path = getenv('APP_KEY_FILE') ?: ($_ENV['APP_KEY_FILE'] ?? '');
        if (! is_string($path) || $path === '' || ! is_file($path) || ! is_readable($path)) {
            return false;
        }

        return trim((string) file_get_contents($path)) !== '';
    }

    public function isEnvironmentManaged(): bool
    {
        foreach (['APP_KEY_FILE', 'DB_PASSWORD_FILE'] as $name) {
            // Only a process-injected secret path is authoritative. A placeholder path from .env.example
            // must not turn a shared-host install into immutable-environment mode.
            $path = getenv($name);
            if (is_string($path) && $path !== '' && is_file($path) && is_readable($path)) {
                return true;
            }
        }

        return false;
    }

    /** @return array{ok: bool, items: list<array{label: string, ok: bool, detail: string, optional?: bool}>} */
    public function requirements(): array
    {
        $requiredExtensions = ['openssl', 'mbstring', 'ctype', 'curl', 'dom', 'fileinfo', 'filter', 'hash', 'json', 'session', 'tokenizer', 'xml', 'xmlreader', 'xmlwriter', 'simplexml', 'gd', 'zip', 'zlib', 'intl', 'sodium'];
        if (! app()->environment(['local', 'testing'])) {
            // Both the DB driver and PhpSpreadsheet's text handling are required in production.
            $requiredExtensions[] = 'pdo_mysql';
            $requiredExtensions[] = 'iconv';
        }
        $missing = array_values(array_filter($requiredExtensions, fn (string $extension): bool => ! $this->extensionLoaded($extension)));
        $extensionDetail = $missing === [] ? 'همهٔ افزونه‌های لازم موجودند' : 'نیازمند: '.implode('، ', $missing);
        if (in_array('sodium', $missing, true)) {
            $extensionDetail .= ' — Sodium در PHP وب بارگذاری نشده است؛ فعال‌بودن خط در php.ini کافی نیست و باید بارگذاری DLL سازگار توسط Apache موفق باشد.';
        }
        $phpOk = version_compare(PHP_VERSION, '8.4.1', '>=');
        $directories = [
            'storage' => $this->ensureWritableDirectory(storage_path()),
            'storage/framework' => $this->ensureWritableDirectory(storage_path('framework')),
            'storage/app/private' => $this->ensureWritableDirectory(storage_path('app/private')),
            'storage/logs' => $this->ensureWritableDirectory(storage_path('logs')),
            'bootstrap/cache' => $this->ensureWritableDirectory(base_path('bootstrap/cache')),
        ];
        $envPath = $this->environmentFile->path();
        $envOk = $this->isEnvironmentManaged()
            || (is_file($envPath) ? is_writable($envPath) && ! is_link($envPath) : is_writable(base_path()) && is_file(base_path('.env.example')));
        $cacheOk = ! app()->configurationIsCached();
        $items = [
            ['label' => 'نسخهٔ PHP', 'ok' => $phpOk, 'detail' => PHP_VERSION.($phpOk ? ' — مناسب' : ' — حداقل نسخهٔ لازم 8.4.1 است')],
            ['label' => 'افزونه‌های PHP', 'ok' => $missing === [], 'detail' => $extensionDetail],
            ['label' => 'دسترسی نوشتن پوشه‌ها', 'ok' => ! in_array(false, $directories, true), 'detail' => implode('، ', array_map(fn (string $name, bool $ok): string => $name.($ok ? ' ✓' : ' ✗'), array_keys($directories), array_values($directories)))],
            ['label' => 'فایل تنظیمات', 'ok' => $envOk, 'detail' => $envOk ? 'آمادهٔ ذخیرهٔ امن تنظیمات' : 'فایل .env یا پوشهٔ پروژه قابل‌نوشتن نیست'],
            ['label' => 'تنظیمات cache لاراول', 'ok' => $cacheOk, 'detail' => $cacheOk ? 'نیازی به پاک‌سازی cache نیست' : 'پیش از نصب، php artisan config:clear را اجرا کنید'],
        ];

        return ['ok' => ! in_array(false, array_column($items, 'ok'), true), 'items' => $items];
    }

    protected function extensionLoaded(string $extension): bool
    {
        return extension_loaded($extension);
    }

    /**
     * Test the supplied DB connection without saving the password to a session or log.
     *
     * @param  array{driver:string,host?:string,port?:string,database:string,username?:string,password?:string,sqlite_path?:string,app_url?:string}  $input
     */
    public function configureDatabase(array $input): void
    {
        if (app()->configurationIsCached()) {
            throw new RuntimeException('پیش از نصب، cache تنظیمات را با php artisan config:clear پاک کنید.');
        }

        $connection = $this->connectionFromInput($input);
        if ($input['driver'] === 'sqlite') {
            $sqlitePath = (string) $input['sqlite_path'];
            if (! is_file($sqlitePath)) {
                $handle = @fopen($sqlitePath, 'xb');
                if ($handle === false) {
                    throw new RuntimeException('فایل SQLite ساخته نشد؛ مسیر پوشه و دسترسی نوشتن را بررسی کنید.');
                }
                fclose($handle);
                @chmod($sqlitePath, 0600);
            }
            if (! is_readable($sqlitePath) || ! is_writable($sqlitePath)) {
                throw new RuntimeException('فایل SQLite باید برای کاربر PHP قابل‌خواندن و نوشتن باشد.');
            }
        }
        config(['database.connections.installer_probe' => $connection]);
        DB::purge('installer_probe');

        try {
            DB::connection('installer_probe')->select('select 1');
            $this->assertSupportedDatabaseVersion('installer_probe');
            $tables = Schema::connection('installer_probe')->getTableListing();
        } catch (Throwable) {
            DB::purge('installer_probe');
            throw new RuntimeException('اتصال برقرار نشد. میزبان، پورت، نام پایگاه‌داده، کاربر و گذرواژه را بررسی کنید؛ جزئیات محرمانه نمایش داده نمی‌شود.');
        }

        DB::purge('installer_probe');
        if ($tables !== []) {
            throw new RuntimeException('این پایگاه‌داده خالی نیست. برای نصب تازه، یک پایگاه‌دادهٔ خالی بسازید؛ نصب‌کننده دادهٔ موجود را تغییر یا حذف نمی‌کند.');
        }

        $environmentManaged = $this->isEnvironmentManaged();
        $appKey = (string) config('app.key');
        if ($environmentManaged && ! $this->hasPermanentApplicationKey()) {
            throw new RuntimeException('APP_KEY در secretهای محیط تنظیم نشده است. ابتدا secret امن برنامه را provision کنید.');
        }
        if (! $environmentManaged && $appKey === '') {
            $appKey = 'base64:'.base64_encode(random_bytes(32));
        }

        if (! $environmentManaged) {
            $url = (string) ($input['app_url'] ?? config('app.url'));
            $this->environmentFile->write([
                'APP_KEY' => $appKey,
                'APP_ENV' => 'production',
                'APP_DEBUG' => 'false',
                'APP_URL' => $url,
                'APP_INSTALLED' => 'false',
                'DB_CONNECTION' => $input['driver'],
                'DB_HOST' => (string) ($input['host'] ?? ''),
                'DB_PORT' => (string) ($input['port'] ?? ''),
                'DB_DATABASE' => $input['driver'] === 'sqlite' ? (string) $input['sqlite_path'] : (string) $input['database'],
                'DB_USERNAME' => (string) ($input['username'] ?? ''),
                'DB_PASSWORD' => (string) ($input['password'] ?? ''),
                'SESSION_DRIVER' => 'database',
                'CACHE_STORE' => 'database',
                'QUEUE_CONNECTION' => 'database',
                'SESSION_SECURE_COOKIE' => str_starts_with($url, 'https://') ? 'true' : 'false',
                'LOG_CHANNEL' => 'zarincode',
            ]);
            app(InstallerBootstrapKey::class)->forget();
        }

        $name = $input['driver'];
        config([
            'database.default' => $name,
            'database.connections.'.$name => $connection,
            'app.key' => $appKey,
        ]);
        DB::purge($name);
        app()->forgetInstance('encrypter');
    }

    public function verifyConfiguredDatabaseIsEmpty(): void
    {
        try {
            DB::connection()->select('select 1');
            $this->assertSupportedDatabaseVersion();
            $tables = Schema::getTableListing();
        } catch (Throwable) {
            throw new RuntimeException('اتصال پایگاه‌دادهٔ پیکربندی‌شده برقرار نشد. تنظیمات .env یا secretهای Compose را بررسی کنید.');
        }

        if ($tables !== []) {
            throw new RuntimeException('پایگاه‌داده خالی نیست؛ نصب‌کننده برای جلوگیری از آسیب، migration را اجرا نمی‌کند.');
        }
    }

    /** @param array<string, mixed> $data */
    /** @return array{demo_import_requested: bool, demo_imported: bool} */
    public function install(array $data): array
    {
        if ($this->isInstalled()) {
            throw new RuntimeException('این برنامه قبلاً نصب شده است.');
        }

        $checks = $this->requirements();
        if (! $checks['ok']) {
            throw new RuntimeException('پیش‌نیازهای نصب کامل نیستند؛ موارد قرمز را در مرحلهٔ اول برطرف کنید.');
        }

        if ((string) config('app.key') === '' || ($this->isEnvironmentManaged() && ! $this->hasPermanentApplicationKey())) {
            throw new RuntimeException('کلید APP_KEY تنظیم نشده است؛ نصب متوقف شد تا داده‌های رمزگذاری‌شده با کلید امن ذخیره شوند.');
        }

        $this->verifyConfiguredDatabaseIsEmpty();

        try {
            $exitCode = Artisan::call('migrate', ['--force' => true, '--no-interaction' => true, '--no-ansi' => true]);
            if ($exitCode !== 0) {
                throw new RuntimeException('migration exit code '.$exitCode);
            }

            if (! Schema::hasTable('lms_installations')) {
                throw new RuntimeException('installation state table was not created');
            }

            $hasher = app(IdentityHasher::class);
            $nationalId = $hasher->normalize((string) $data['national_id']);
            $userId = (string) Str::ulid();
            $organizationId = (string) Str::ulid();
            $slug = strtolower((string) $data['organization_slug']);

            DB::transaction(function () use ($data, $hasher, $nationalId, $userId, $organizationId, $slug): void {
                $user = User::create([
                    'id' => $userId,
                    'name' => $data['admin_name'],
                    'national_id' => $nationalId,
                    'national_id_hash' => $hasher->hash($nationalId),
                    'email' => strtolower((string) $data['admin_email']),
                    'phone' => $data['admin_phone'] ?: null,
                    'phone_verified_at' => $data['admin_phone'] ? now() : null,
                    'password' => $data['admin_password'],
                    'status' => 'active',
                    'is_platform_admin' => true,
                ]);

                $organization = Organization::create([
                    'id' => $organizationId,
                    'name' => $data['organization_name'],
                    'slug' => $slug,
                    'type' => 'school',
                    'status' => 'active',
                ]);

                OrganizationMembership::create([
                    'id' => (string) Str::ulid(),
                    'organization_id' => $organization->id,
                    'user_id' => $user->id,
                    'role_key' => 'school_manager',
                    'permissions' => [],
                    'status' => 'active',
                ]);

                DB::table('lms_installations')->insert([
                    'id' => 1,
                    'organization_id' => $organization->id,
                    'admin_user_id' => $user->id,
                    'installed_at' => now(),
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            });
        } catch (Throwable) {
            // Do not expose SQL, submitted credentials, or the administrator password in HTTP output.
            throw new RuntimeException('نصب کامل نشد. هیچ جدولی حذف نشده است. برای جلوگیری از آسیب، پایگاه‌دادهٔ نیمه‌نصب‌شده را خودکار پاک نمی‌کنیم؛ گزارش سرور را بررسی و در صورت نیاز یک DB آزمایشی خالی تازه بسازید.');
        }

        if (! $this->isEnvironmentManaged()) {
            $this->environmentFile->write([
                'APP_NAME' => (string) $data['organization_name'],
                'APP_INSTALLED' => 'true',
            ]);
        }

        $directory = dirname($this->lockPath());
        if (is_dir($directory) && is_writable($directory)) {
            @file_put_contents($this->lockPath(), 'installed '.gmdate('c').PHP_EOL, LOCK_EX);
            @chmod($this->lockPath(), 0600);
        }

        $demoImportRequested = (bool) ($data['import_demo'] ?? false);
        $demoImported = false;
        if ($demoImportRequested && config('demo.enabled')) {
            try {
                ($this->demoWorkspace ?? app(DemoWorkspaceManager::class))->import();
                $demoImported = true;
            } catch (Throwable $error) {
                report($error);
                logger()->warning('Installer completed but the optional synthetic demo import failed.', ['exception' => get_class($error)]);
            }
        }

        return ['demo_import_requested' => $demoImportRequested, 'demo_imported' => $demoImported];
    }

    private function ensureWritableDirectory(string $path): bool
    {
        if (is_link($path)) {
            return false;
        }
        if (! is_dir($path) && is_writable(dirname($path))) {
            @mkdir($path, 0750, true);
        }

        return is_dir($path) && is_writable($path);
    }

    private function assertSupportedDatabaseVersion(?string $connection = null): void
    {
        $connectionName = $connection ?? null;
        $driver = $connectionName
            ? config('database.connections.'.$connectionName.'.driver')
            : DB::connection()->getDriverName();
        if (in_array($driver, ['sqlite'], true)) {
            return;
        }

        $row = $connectionName
            ? DB::connection($connectionName)->selectOne('select version() as version')
            : DB::selectOne('select version() as version');
        $version = (string) ($row->version ?? '');
        $mariaDb = stripos($version, 'mariadb') !== false || $driver === 'mariadb';
        $matched = $mariaDb
            ? preg_match('/(\\d+\\.\\d+(?:\\.\\d+)?)-MariaDB/i', $version, $matches)
            : preg_match('/\\A(\\d+\\.\\d+(?:\\.\\d+)?)/', $version, $matches);
        if ($matched !== 1) {
            throw new RuntimeException('نسخهٔ پایگاه‌داده قابل‌شناسایی نیست؛ از MySQL 8.0.32+ یا MariaDB 11.4+ استفاده کنید.');
        }

        $minimum = $mariaDb ? '11.4.0' : '8.0.32';
        if (version_compare($matches[1], $minimum, '<')) {
            throw new RuntimeException('نسخهٔ پایگاه‌داده پشتیبانی نمی‌شود؛ حداقل MySQL 8.0.32 یا MariaDB 11.4 لازم است.');
        }
    }

    /** @param array<string, mixed> $input @return array<string, mixed> */
    private function connectionFromInput(array $input): array
    {
        $driver = (string) $input['driver'];
        if ($driver === 'sqlite') {
            if (! app()->environment(['local', 'testing'])) {
                throw new RuntimeException('SQLite برای نصب production مجاز نیست؛ از MySQL یا MariaDB استفاده کنید.');
            }

            $path = (string) $input['sqlite_path'];
            if ($path === ':memory:' || is_link($path) || ! str_ends_with(strtolower($path), '.sqlite')) {
                throw new RuntimeException('برای SQLite از یک فایل .sqlite واقعی و غیر symbolic link استفاده کنید.');
            }
            if (app()->environment('local')) {
                $parent = realpath(dirname($path));
                $allowedRoots = [realpath(database_path()), realpath(storage_path('app'))];
                $allowed = $parent !== false && array_filter($allowedRoots, fn ($root): bool => is_string($root) && ($parent === $root || str_starts_with($parent, $root.DIRECTORY_SEPARATOR))) !== [];
                if (! $allowed) {
                    throw new RuntimeException('فایل SQLite محلی باید داخل database/ یا storage/app/ باشد.');
                }
            }

            return [
                'driver' => 'sqlite',
                'url' => null,
                'database' => $path,
                'prefix' => '',
                'foreign_key_constraints' => true,
                'busy_timeout' => 5000,
                'journal_mode' => 'WAL',
                'synchronous' => 'NORMAL',
                'transaction_mode' => 'DEFERRED',
            ];
        }

        return [
            'driver' => $driver,
            'url' => null,
            'host' => (string) $input['host'],
            'port' => (string) $input['port'],
            'database' => (string) $input['database'],
            'username' => (string) $input['username'],
            'password' => (string) $input['password'],
            'unix_socket' => '',
            'charset' => 'utf8mb4',
            'collation' => 'utf8mb4_unicode_ci',
            'prefix' => '',
            'prefix_indexes' => true,
            'strict' => true,
            'engine' => null,
            'options' => [\PDO::ATTR_TIMEOUT => 5],
        ];
    }
}
