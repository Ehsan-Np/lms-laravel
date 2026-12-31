<?php

namespace Tests\Unit;

use App\Services\DatabasePortDiscovery;
use PHPUnit\Framework\TestCase;

class DatabasePortDiscoveryTest extends TestCase
{
    private string $directory;

    protected function setUp(): void
    {
        parent::setUp();
        $this->directory = sys_get_temp_dir().'/schoolyar-db-port-'.bin2hex(random_bytes(8));
        mkdir($this->directory, 0700, true);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->directory.'/*') ?: [] as $path) {
            if (is_file($path) || is_link($path)) {
                unlink($path);
            }
        }
        if (is_dir($this->directory)) {
            rmdir($this->directory);
        }
        parent::tearDown();
    }

    public function test_explicit_database_port_in_host_environment_has_priority(): void
    {
        $result = (new DatabasePortDiscovery)->discover([
            'DB_PORT' => '24117',
            'MYSQL_PORT' => '3307',
        ], []);

        $this->assertSame(24117, $result['port']);
        $this->assertTrue($result['detected']);
        $this->assertStringContainsString('DB_PORT', $result['source']);
    }

    public function test_local_xampp_configuration_overrides_a_stale_conventional_db_port(): void
    {
        $ini = $this->directory.'/my.ini';
        file_put_contents($ini, "[mysqld]\nport=24318\n");

        $result = (new DatabasePortDiscovery)->discover([
            'DB_HOST' => '127.0.0.1',
            'DB_PORT' => '3306',
        ], [$ini]);

        $this->assertSame(24318, $result['port']);
        $this->assertTrue($result['detected']);
        $this->assertStringContainsString('my.ini', $result['source']);
    }

    public function test_remote_database_keeps_its_explicit_port_instead_of_using_local_server_config(): void
    {
        $ini = $this->directory.'/my.ini';
        file_put_contents($ini, "[mysqld]\nport=24318\n");

        $result = (new DatabasePortDiscovery)->discover([
            'DB_HOST' => 'db.example.test',
            'DB_PORT' => '3306',
        ], [$ini]);

        $this->assertSame(3306, $result['port']);
        $this->assertTrue($result['detected']);
        $this->assertStringContainsString('DB_PORT', $result['source']);
    }

    public function test_port_is_extracted_from_database_url(): void
    {
        $result = (new DatabasePortDiscovery)->discover([
            'DB_URL' => 'mysql://school:secret@db.example.test:24567/schoolyar',
            'DB_PORT' => '3306',
        ], []);

        $this->assertSame(24567, $result['port']);
        $this->assertTrue($result['detected']);
        $this->assertStringContainsString('DB_URL', $result['source']);
    }

    public function test_custom_xampp_server_port_is_read_from_mysqld_section(): void
    {
        $ini = $this->directory.'/my.ini';
        file_put_contents($ini, "[client]\nport=3306\n\n[mysqld]\nport=23317\n");

        $result = (new DatabasePortDiscovery)->discover([], [$ini]);

        $this->assertSame(23317, $result['port']);
        $this->assertTrue($result['detected']);
        $this->assertStringContainsString('my.ini', $result['source']);
    }

    public function test_client_only_port_is_not_misrepresented_as_server_port(): void
    {
        $ini = $this->directory.'/client-only.cnf';
        file_put_contents($ini, "[client]\nport=23317\n");

        $result = (new DatabasePortDiscovery)->discover([], [$ini]);

        $this->assertSame(3306, $result['port']);
        $this->assertFalse($result['detected']);
        $this->assertStringContainsString('نه تشخیص قطعی', $result['message']);
    }

    public function test_invalid_ports_are_ignored_instead_of_being_suggested(): void
    {
        $result = (new DatabasePortDiscovery)->discover(['DB_PORT' => '70000'], []);

        $this->assertSame(3306, $result['port']);
        $this->assertFalse($result['detected']);
    }
}
