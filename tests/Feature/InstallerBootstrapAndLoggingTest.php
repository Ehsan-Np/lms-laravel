<?php

namespace Tests\Feature;

use App\Providers\AppServiceProvider;
use App\Services\InstallerService;
use App\Support\Installer\InstallerBootstrapKey;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Tests\TestCase;

class InstallerBootstrapAndLoggingTest extends TestCase
{
    private string $directory;

    protected function setUp(): void
    {
        parent::setUp();
        $this->directory = sys_get_temp_dir().'/schoolyar-bootstrap-test-'.bin2hex(random_bytes(8));
        mkdir($this->directory, 0700, true);
    }

    protected function tearDown(): void
    {
        $this->removeDirectory($this->directory);
        parent::tearDown();
    }

    public function test_fresh_install_bootstraps_a_persistent_encryption_key_before_laravel_middleware_runs(): void
    {
        config(['app.key' => '', 'app.installed' => false]);
        app()->instance(InstallerBootstrapKey::class, new InstallerBootstrapKey($this->directory.'/framework/install-bootstrap.key'));
        (new AppServiceProvider(app()))->register();
        app()->forgetInstance('encrypter');

        $key = (string) config('app.key');
        $this->assertMatchesRegularExpression('/\Abase64:[A-Za-z0-9+\/=]+\z/', $key);
        $this->assertSame($key, trim((string) file_get_contents($this->directory.'/framework/install-bootstrap.key')));
        $this->get('/install')->assertOk()->assertSee('بیایید مدرسه‌یار را راه‌اندازی کنیم');
    }

    public function test_application_bootstrap_does_not_probe_mysql_before_the_installer_route(): void
    {
        config([
            'app.key' => '',
            'app.installed' => false,
            'database.default' => 'mysql',
            'database.connections.mysql.host' => '127.0.0.1',
            'database.connections.mysql.port' => 1,
        ]);
        DB::purge('mysql');
        app()->instance(InstallerBootstrapKey::class, new InstallerBootstrapKey($this->directory.'/framework/install-bootstrap.key'));
        $installer = \Mockery::mock(InstallerService::class);
        $installer->shouldNotReceive('isInstalled');
        app()->instance(InstallerService::class, $installer);

        (new AppServiceProvider(app()))->register();

        $this->assertNotSame('', config('app.key'));
        $this->assertFileExists($this->directory.'/framework/install-bootstrap.key');
    }

    public function test_installer_bootstrap_key_is_not_generated_for_an_already_installed_application(): void
    {
        config(['app.key' => '', 'app.installed' => true]);
        app()->instance(InstallerBootstrapKey::class, new InstallerBootstrapKey($this->directory.'/framework/install-bootstrap.key'));

        (new AppServiceProvider(app()))->register();

        $this->assertSame('', config('app.key'));
        $this->assertFileDoesNotExist($this->directory.'/framework/install-bootstrap.key');
    }

    public function test_app_boot_renames_the_legacy_laravel_log_to_the_requested_filename(): void
    {
        $storage = $this->directory.'/storage';
        mkdir($storage.'/logs', 0700, true);
        file_put_contents($storage.'/logs/laravel.log', 'previous-500-entry'.PHP_EOL);
        app()->useStoragePath($storage);

        (new AppServiceProvider(app()))->boot();

        $this->assertFileExists($storage.'/logs/zarincode-log.log');
        $this->assertFileDoesNotExist($storage.'/logs/laravel.log');
        $this->assertStringContainsString('previous-500-entry', (string) file_get_contents($storage.'/logs/zarincode-log.log'));
    }

    public function test_app_boot_creates_the_requested_zarincode_log_file(): void
    {
        $storage = $this->directory.'/storage';
        mkdir($storage.'/logs', 0700, true);
        app()->useStoragePath($storage);

        (new AppServiceProvider(app()))->boot();

        $this->assertFileExists($storage.'/logs/zarincode-log.log');
        $this->assertSame('zarincode-log.log', basename((string) config('logging.channels.zarincode.path')));

        $testLog = $this->directory.'/zarincode-log.log';
        config(['logging.channels.zarincode.path' => $testLog]);
        app('log')->forgetChannel('zarincode');
        Log::channel('zarincode')->error('installer-log-channel-probe');
        $this->assertStringContainsString('installer-log-channel-probe', (string) file_get_contents($testLog));
    }

    private function removeDirectory(string $path): void
    {
        if (! is_dir($path)) {
            return;
        }
        $items = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($path, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($items as $item) {
            $item->isDir() ? rmdir($item->getPathname()) : unlink($item->getPathname());
        }
        rmdir($path);
    }
}
