<?php

namespace Tests\Feature;

use App\Models\Organization;
use App\Models\User;
use App\Services\DatabasePortDiscovery;
use App\Services\InstallerService;
use App\Support\Installer\EnvironmentFile;
use Dotenv\Dotenv;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

class InstallerWizardTest extends TestCase
{
    private string $directory;

    private string $environmentPath;

    private string $lockPath;

    private string $rateLimitPath;

    protected function setUp(): void
    {
        parent::setUp();
        $this->directory = sys_get_temp_dir().'/schoolyar-installer-test-'.bin2hex(random_bytes(8));
        mkdir($this->directory, 0700, true);
        $this->environmentPath = $this->directory.'/.env';
        $this->lockPath = $this->directory.'/installed.lock';
        $this->rateLimitPath = $this->directory.'/rate-limit';
        config(['app.installer_rate_limit_path' => $this->rateLimitPath]);
        app()->instance(EnvironmentFile::class, new EnvironmentFile($this->environmentPath));
        app()->instance(InstallerService::class, new InstallerService(new EnvironmentFile($this->environmentPath), $this->lockPath));
    }

    protected function tearDown(): void
    {
        putenv('APP_KEY_FILE');
        $this->removeDirectory($this->directory);
        parent::tearDown();
    }

    public function test_installer_has_a_short_preflight_and_requires_its_double_submit_csrf_token(): void
    {
        $this->get('/')->assertRedirect('/install');
        $this->get('/install')->assertOk()->assertSee('بیایید مدرسه‌یار را راه‌اندازی کنیم');
        $page = $this->get('/install/database')->assertOk();
        $token = $this->csrfToken($page);

        $this->post('/install/database', [
            '_install_csrf' => $token,
            'driver' => 'mysql',
            'host' => '127.0.0.1',
            'port' => '1',
            'database' => 'schoolyar_test',
            'username' => 'install_user',
            'password' => 'DO-NOT-LEAK-this-secret-123',
            'app_url' => 'https://school.example.test',
        ])->assertStatus(419);

        // Refresh after rejection; the form and raw CSRF cookie must match for retry.
        $page = $this->get('/install/database')->assertOk();
        $token = $this->csrfToken($page);
        $response = $this->withUnencryptedCookie('schoolyar_install_csrf', $token)->post('/install/database', [
            '_install_csrf' => $token,
            'driver' => 'mysql',
            'host' => '127.0.0.1',
            'port' => '1',
            'database' => 'schoolyar_test',
            'username' => 'install_user',
            'password' => 'DO-NOT-LEAK-this-secret-123',
            'app_url' => 'https://school.example.test',
        ]);

        $response->assertStatus(422)->assertDontSee('DO-NOT-LEAK-this-secret-123');
        $this->assertSame($token, $this->csrfToken($response), 'A validation error must leave a usable retry token.');
        $this->assertSame($token, $response->getCookie('schoolyar_install_csrf', false)?->getValue());
        $this->assertFileDoesNotExist($this->environmentPath, 'Failed connection attempts must not persist credentials.');
    }

    public function test_installer_opens_and_uses_subdirectory_links_when_deployed_under_apache_subfolder(): void
    {
        $serverVariables = [
            'SCRIPT_NAME' => '/l/index.php',
            'PHP_SELF' => '/l/index.php',
            'SCRIPT_FILENAME' => '/var/www/htdocs/l/index.php',
            'HTTP_HOST' => 'localhost',
        ];
        $rootServerVariables = $serverVariables + ['REQUEST_URI' => '/l/'];
        $this->withServerVariables($rootServerVariables)->get('/l/')->assertRedirect('http://localhost/l/install');

        $serverVariables['REQUEST_URI'] = '/l/install';
        $response = $this->withServerVariables($serverVariables)->get('/l/install');
        $response->assertOk()->assertSee('بیایید مدرسه‌یار را راه‌اندازی کنیم')->assertSee('/l/install/database')
            ->assertSee('نسخهٔ '.config('app.version'));
        $cookie = $response->getCookie('schoolyar_install_csrf', false);
        $this->assertSame('/l/install', $cookie?->getPath());

        $this->assertStringContainsString('href="http://localhost/l/install/database"', $response->getContent());
        $this->assertStringContainsString('http://localhost/l/fonts/builtin/faces.css', $response->getContent(), 'The local bundled font stylesheet must honor Apache subdirectory deployment.');
    }

    public function test_three_step_installer_migrates_an_empty_sqlite_database_creates_admin_and_optionally_imports_demo(): void
    {
        config(['demo.enabled' => true]);
        $database = $this->directory.'/new-install.sqlite';
        $page = $this->get('/install/database')->assertOk();
        $token = $this->csrfToken($page);
        $databaseResponse = $this->withUnencryptedCookie('schoolyar_install_csrf', $token)->post('/install/database', [
            '_install_csrf' => $token,
            'driver' => 'sqlite',
            'sqlite_path' => $database,
            'app_url' => 'https://school.example.test',
        ]);
        $databaseResponse->assertRedirect('/install/administrator');

        $adminPage = $this->get('/install/administrator');
        $adminPage->assertOk()->assertSee('مدیر سامانه و مدرسهٔ نخست');
        $token = $this->csrfToken($adminPage);
        $password = 'Safe-Installer-Password-2026!';

        $complete = $this->withUnencryptedCookie('schoolyar_install_csrf', $token)->post('/install/complete', [
            '_install_csrf' => $token,
            'admin_name' => 'Workspace Installer Admin',
            'admin_email' => 'first-admin@example.test',
            'admin_phone' => '09120000000',
            'national_id' => '1234567891',
            'admin_password' => $password,
            'admin_password_confirmation' => $password,
            'organization_name' => 'آموزشگاه نمونه',
            'organization_slug' => 'school-example',
            'import_demo' => '1',
        ]);

        $complete->assertOk()->assertSee('مدرسه‌یار آمادهٔ شروع است')->assertSee('first-admin@example.test')->assertSee('دمو درون‌ریزی شد')->assertDontSee($password);
        $this->assertFileExists($this->lockPath);
        $this->assertSame('true', Dotenv::parse((string) file_get_contents($this->environmentPath))['APP_INSTALLED']);
        $this->assertSame(0600, fileperms($this->environmentPath) & 0777);

        config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => $database]);
        DB::purge('sqlite');
        $user = User::where('email', 'first-admin@example.test')->firstOrFail();
        $organization = Organization::where('slug', 'school-example')->firstOrFail();
        $demoOrganization = Organization::where('slug', 'schoolyar-demo')->firstOrFail();
        $this->assertSame(1, DB::table('lms_installations')->count(), 'Demo import must not create or replace the install anchor.');
        $this->assertDatabaseHas('students', ['organization_id' => $demoOrganization->id]);
        $this->assertTrue($user->is_platform_admin);
        $this->assertSame('1234567891', $user->national_id);
        $this->assertDatabaseHas('organization_memberships', [
            'organization_id' => $organization->id,
            'user_id' => $user->id,
            'role_key' => 'school_manager',
            'status' => 'active',
        ]);
        $this->assertDatabaseHas('lms_installations', ['id' => 1, 'organization_id' => $organization->id]);
        $this->get('/install')->assertRedirect('/');
    }

    public function test_environment_managed_mode_does_not_ask_for_or_rewrite_secrets(): void
    {
        $secretFile = $this->directory.'/compose-app-key';
        file_put_contents($secretFile, 'test-only-key');
        putenv('APP_KEY_FILE='.$secretFile);

        $page = $this->get('/install/database')->assertOk()
            ->assertSee('تنظیمات از محیط سرور می‌آیند')
            ->assertDontSee('name="password"');
        $token = $this->csrfToken($page);
        $this->withUnencryptedCookie('schoolyar_install_csrf', $token)->post('/install/database', [
            '_install_csrf' => $token,
        ])->assertRedirect('/install/administrator');

        $this->assertFileDoesNotExist($this->environmentPath, 'Environment-managed setup must not write or copy secrets to .env.');
    }

    public function test_database_form_prefills_and_identifies_the_host_detected_port(): void
    {
        $this->app->instance(DatabasePortDiscovery::class, new class extends DatabasePortDiscovery
        {
            public function discover(?array $environment = null, ?array $configurationFiles = null): array
            {
                return [
                    'port' => 24117,
                    'detected' => true,
                    'source' => 'تنظیمات آزمایشی میزبان',
                    'message' => 'پورت از تنظیمات آزمایشی میزبان خوانده شد.',
                ];
            }
        });

        $this->get('/install/database')->assertOk()
            ->assertSee('value="24117"', escape: false)
            ->assertSee('تنظیمات آزمایشی میزبان');
    }

    public function test_missing_sodium_is_a_blocking_prerequisite_and_explains_php_web_loading(): void
    {
        $composer = json_decode((string) file_get_contents(base_path('composer.json')), true, flags: JSON_THROW_ON_ERROR);
        $this->assertSame('*', $composer['require']['ext-sodium'], 'Composer must enforce the Sodium dependency outside the installer too.');

        $service = new class(new EnvironmentFile($this->environmentPath), $this->lockPath) extends InstallerService
        {
            protected function extensionLoaded(string $extension): bool
            {
                return $extension === 'sodium' ? false : parent::extensionLoaded($extension);
            }
        };
        $checks = $service->requirements();
        $extensions = collect($checks['items'])->firstWhere('label', 'افزونه‌های PHP');

        $this->assertNotNull($extensions);
        $this->assertFalse($extensions['ok']);
        $this->assertFalse($checks['ok'], 'Sodium must remain a blocking prerequisite for the installer.');
        $this->assertStringContainsString('sodium', mb_strtolower($extensions['detail']));
        $this->assertStringContainsString('php.ini', $extensions['detail']);
    }

    public function test_installer_uses_the_bundled_arad_font_in_its_shared_layout(): void
    {
        $response = $this->get('/install')->assertOk()
            ->assertSee('fonts/builtin/faces.css')
            ->assertSee('font-family:"Arad",sans-serif', escape: false);

        $this->assertStringContainsString('fonts/builtin/faces.css', $response->getContent());
        foreach (['welcome', 'database', 'administrator', 'complete'] as $view) {
            $template = (string) file_get_contents(resource_path('views/installer/'.$view.'.blade.php'));
            $this->assertStringContainsString("@extends('installer.layout'", $template, $view.' must use the common font-enabled installer layout.');
        }
    }

    public function test_installer_pages_work_before_app_key_and_database_sessions_exist(): void
    {
        config(['app.key' => '']);
        app()->forgetInstance('encrypter');

        $this->get('/install')->assertOk()->assertSee('بیایید مدرسه‌یار را راه‌اندازی کنیم');
        $page = $this->get('/install/database')->assertOk();
        $this->assertNotNull($page->getCookie('schoolyar_install_csrf', false));
        $this->assertNull($page->getCookie(config('session.cookie'), false), 'The installer must not require a Laravel session cookie.');
    }

    public function test_installer_uses_non_database_sessions_even_if_web_middleware_is_still_cached(): void
    {
        config([
            'session.driver' => 'database',
            'database.default' => 'mysql',
            'database.connections.mysql.host' => '127.0.0.1',
            'database.connections.mysql.port' => 1,
            'database.connections.mysql.database' => 'missing',
            'database.connections.mysql.username' => 'missing',
            'database.connections.mysql.password' => '',
        ]);
        DB::purge('mysql');

        // Simulates an old cached route that still wraps installer URLs in Laravel's web group.
        Route::middleware('web')->get('/install/session-regression-probe', fn () => response('ok'));
        Route::middleware('web')->post('/install/session-regression-probe', fn () => response('ok'));

        $this->get('/install/session-regression-probe')->assertOk()->assertSeeText('ok');
        // The custom double-submit check remains on the actual installer routes; this verifies
        // the legacy web group won't require its separate session-backed _token field.
        $this->post('/install/session-regression-probe')->assertOk()->assertSeeText('ok');
    }

    public function test_environment_writer_preserves_special_characters_and_sets_private_permissions(): void
    {
        $password = 'p@ss$word#"\\\\with-spaces';
        (new EnvironmentFile($this->environmentPath))->write(['DB_PASSWORD' => $password]);

        $parsed = Dotenv::parse((string) file_get_contents($this->environmentPath));
        $this->assertSame($password, $parsed['DB_PASSWORD']);
        $this->assertSame(0600, fileperms($this->environmentPath) & 0777);
    }

    public function test_installer_refuses_to_change_a_nonempty_database(): void
    {
        $database = $this->directory.'/occupied.sqlite';
        $pdo = new \PDO('sqlite:'.$database);
        $pdo->exec('CREATE TABLE keep_me (id INTEGER PRIMARY KEY)');
        $pdo->exec('INSERT INTO keep_me (id) VALUES (41)');
        $pdo = null;

        $page = $this->get('/install/database')->assertOk();
        $token = $this->csrfToken($page);
        $response = $this->withUnencryptedCookie('schoolyar_install_csrf', $token)->post('/install/database', [
            '_install_csrf' => $token,
            'driver' => 'sqlite',
            'sqlite_path' => $database,
            'app_url' => 'https://school.example.test',
        ]);

        $response->assertStatus(422)->assertSee('این پایگاه‌داده خالی نیست');
        $this->assertFileDoesNotExist($this->environmentPath);
        $pdo = new \PDO('sqlite:'.$database);
        $this->assertSame(41, (int) $pdo->query('SELECT id FROM keep_me')->fetchColumn());
    }

    private function csrfToken(TestResponse $response): string
    {
        $this->assertContains($response->getStatusCode(), [200, 422]);
        preg_match('/name="_install_csrf" value="([a-f0-9]{64})"/', $response->getContent(), $matches);
        $this->assertArrayHasKey(1, $matches, 'The installer form must contain a CSRF token.');

        return $matches[1];
    }

    private function removeDirectory(string $directory): void
    {
        if (! is_dir($directory)) {
            return;
        }
        foreach (scandir($directory) ?: [] as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            $path = $directory.'/'.$entry;
            is_dir($path) ? $this->removeDirectory($path) : @unlink($path);
        }
        @rmdir($directory);
    }
}
