<?php

namespace Tests\Unit;

use App\Services\WebUpdater;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\File;
use RuntimeException;
use Tests\TestCase;
use ZipArchive;

class WebUpdaterPackageTest extends TestCase
{
    private string $temp;

    protected function setUp(): void
    {
        parent::setUp();
        $this->temp = sys_get_temp_dir().'/schoolyar-updater-'.bin2hex(random_bytes(8));
        mkdir($this->temp, 0700, true);
        config(['app.installed' => true, 'updater.max_package_bytes' => 5_000_000, 'updater.max_uncompressed_bytes' => 10_000_000, 'updater.max_files' => 100]);
        foreach (['root/app', 'root/bootstrap/cache', 'root/config', 'root/database', 'root/public', 'root/resources', 'root/routes', 'root/vendor', 'data'] as $directory) {
            mkdir($this->temp.'/'.$directory, 0700, true);
        }
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->temp);
        parent::tearDown();
    }

    public function test_release_package_is_prepared_only_when_manifest_and_every_file_checksum_match(): void
    {
        $archive = $this->makeArchive([
            'artisan' => "<?php echo 'artisan';",
            'bootstrap/app.php' => "<?php return 'app';",
            'bootstrap/cache/packages.php' => '<?php return [];',
            'bootstrap/cache/services.php' => '<?php return [];',
            'composer.json' => '{"name":"schoolyar/test"}',
            'vendor/autoload.php' => '<?php return true;',
            'public/build/manifest.json' => '{"resources/js/app.tsx":{"file":"assets/main.js"}}',
        ]);
        $updater = new WebUpdater($this->temp.'/root', $this->temp.'/data/updater');
        $prepared = $updater->prepareUpload(new UploadedFile($archive, 'schoolyar-release.zip', 'application/zip', null, true));

        $this->assertSame('madreseyar-v1.0.0', $prepared['version']);
        $this->assertSame(7, $prepared['file_count']);
        $this->assertMatchesRegularExpression('/\A[a-f0-9]{64}\z/', $prepared['sha256']);
        $this->assertTrue($updater->status()['prepared']);
    }

    public function test_release_package_requires_laravel_package_discovery_manifests(): void
    {
        $archive = $this->makeArchive([
            'artisan' => 'a',
            'bootstrap/app.php' => 'b',
            'composer.json' => 'c',
            'vendor/autoload.php' => 'd',
            'public/build/manifest.json' => 'e',
        ], false);
        $updater = new WebUpdater($this->temp.'/root', $this->temp.'/data/updater');

        try {
            $updater->prepareUpload(new UploadedFile($archive, 'missing-package-manifests.zip', 'application/zip', null, true));
            $this->fail('A release without package discovery manifests must not be accepted.');
        } catch (RuntimeException $error) {
            $this->assertStringContainsString('bootstrap/cache/packages.php', $error->getMessage());
        }
    }

    public function test_release_package_rejects_path_traversal_before_extracting_any_file(): void
    {
        $contents = [
            'artisan' => 'a',
            'bootstrap/app.php' => 'b',
            'bootstrap/cache/packages.php' => 'p',
            'bootstrap/cache/services.php' => 's',
            'composer.json' => 'c',
            'vendor/autoload.php' => 'd',
            'public/build/manifest.json' => 'e',
            '../escaped.php' => 'must-not-write',
        ];
        $archive = $this->makeArchive($contents);
        $updater = new WebUpdater($this->temp.'/root', $this->temp.'/data/updater');

        try {
            $updater->prepareUpload(new UploadedFile($archive, 'unsafe.zip', 'application/zip', null, true));
            $this->fail('Traversal path should be rejected.');
        } catch (RuntimeException $error) {
            $this->assertStringContainsString('فهرست یا checksum', $error->getMessage());
        }
        $this->assertFileDoesNotExist($this->temp.'/escaped.php');
    }

    public function test_downloader_rejects_local_hosts_before_making_any_http_request(): void
    {
        $updater = new WebUpdater($this->temp.'/root', $this->temp.'/data/updater');

        try {
            $updater->prepareDownload('https://localhost/private.zip');
            $this->fail('Private network destinations must be denied.');
        } catch (RuntimeException $error) {
            $this->assertStringContainsString('شبکهٔ خصوصی', $error->getMessage());
        }
    }

    private function makeArchive(array $files, bool $includePackageManifests = true): string
    {
        if ($includePackageManifests) {
            $files['bootstrap/cache/packages.php'] = '<?php return [];';
            $files['bootstrap/cache/services.php'] = '<?php return [];';
        }
        $path = $this->temp.'/release-'.bin2hex(random_bytes(4)).'.zip';
        $zip = new ZipArchive;
        $this->assertSame(true, $zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE));
        $hashes = [];
        foreach ($files as $name => $contents) {
            $zip->addFromString($name, $contents);
            $hashes[$name] = hash('sha256', $contents);
        }
        $manifest = json_encode(['product' => 'schoolyar-lms', 'package_format' => 1, 'version' => 'madreseyar-v1.0.0', 'files' => $hashes], JSON_THROW_ON_ERROR);
        $zip->addFromString('schoolyar-release.json', $manifest);
        $zip->close();

        return $path;
    }
}
