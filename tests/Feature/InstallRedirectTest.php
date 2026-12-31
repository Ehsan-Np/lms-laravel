<?php

namespace Tests\Feature;

use App\Http\Middleware\UseFileSessionsForInstaller;
use Illuminate\Http\Request;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class InstallRedirectTest extends TestCase
{
    public function test_uninstalled_site_entry_paths_redirect_to_the_installer(): void
    {
        $this->get('/')->assertRedirect('/install')->assertHeader('Cache-Control', 'no-store, private');
        $this->get('/students')->assertRedirect('/install');
    }

    public function test_root_redirect_does_not_start_a_database_session_before_installation(): void
    {
        $this->simulateUnreachableDatabaseWithDatabaseSessions();

        $this->get('/')->assertRedirect('/install');
    }

    public function test_installer_pages_work_with_database_session_setting_even_if_mysql_is_down(): void
    {
        $this->simulateUnreachableDatabaseWithDatabaseSessions();

        $this->get('/install')->assertOk();
        $this->assertSame('database', config('session.driver'), 'The file-session override must be request-scoped.');
        $this->get('/install/database')->assertOk();
    }

    public function test_xampp_subdirectory_root_redirects_before_starting_database_session(): void
    {
        $this->simulateUnreachableDatabaseWithDatabaseSessions();

        $serverVariables = [
            'SCRIPT_NAME' => '/m/index.php',
            'PHP_SELF' => '/m/index.php',
            'SCRIPT_FILENAME' => 'C:/xampp/htdocs/m/index.php',
            'HTTP_HOST' => 'localhost',
            'REQUEST_URI' => '/m/',
        ];

        $this->withServerVariables($serverVariables)
            ->get('/m/')
            ->assertRedirect('http://localhost/m/install');
    }

    public function test_installed_application_shell_does_not_start_database_session_on_page_load(): void
    {
        $this->simulateUnreachableDatabaseWithDatabaseSessions();
        config(['app.installed' => true]);

        $this->get('/')->assertOk()->assertSee('<div id="root"></div>', escape: false);
    }

    public function test_readiness_route_reports_database_outage_instead_of_failing_in_session_start(): void
    {
        $this->simulateUnreachableDatabaseWithDatabaseSessions();
        config(['app.installed' => true]);

        $this->get('/ready')->assertStatus(503)->assertJson(['status' => 'unavailable']);
    }

    public function test_global_fallback_covers_a_cached_web_start_session_middleware(): void
    {
        $this->simulateUnreachableDatabaseWithDatabaseSessions();
        config(['app.installed' => true]);
        $sessionDirectory = sys_get_temp_dir().'/schoolyar-session-fallback-'.bin2hex(random_bytes(6));
        mkdir($sessionDirectory, 0700, true);
        config(['session.files' => $sessionDirectory]);

        try {
            $middleware = app(UseFileSessionsForInstaller::class);
            $response = $middleware->handle(
                Request::create('/legacy-shell-probe', 'GET'),
                fn (Request $request) => app(StartSession::class)->handle($request, fn () => response('ok')),
            );

            $this->assertSame('ok', $response->getContent());
            $this->assertSame('database', config('session.driver'), 'The fallback must be request-scoped.');
        } finally {
            foreach (glob($sessionDirectory.'/*') ?: [] as $file) {
                @unlink($file);
            }
            @rmdir($sessionDirectory);
        }
    }

    private function simulateUnreachableDatabaseWithDatabaseSessions(): void
    {
        config([
            'app.installed' => false,
            'session.driver' => 'database',
            'database.default' => 'mysql',
            'database.connections.mysql.host' => '127.0.0.1',
            'database.connections.mysql.port' => 1,
            'database.connections.mysql.database' => 'missing',
            'database.connections.mysql.username' => 'missing',
            'database.connections.mysql.password' => '',
        ]);
        DB::purge('mysql');
    }
}
