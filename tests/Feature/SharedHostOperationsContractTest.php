<?php

namespace Tests\Feature;

use Illuminate\Console\Scheduling\Schedule;
use Tests\TestCase;

class SharedHostOperationsContractTest extends TestCase
{
    public function test_shared_host_backup_marks_the_verified_manifest_and_deploy_checks_it(): void
    {
        $backup = file_get_contents(base_path('ops/backup-shared-host.sh'));
        $deploy = file_get_contents(base_path('ops/deploy-shared-host.sh'));
        $restore = file_get_contents(base_path('ops/restore-shared-host-drill.sh'));

        $this->assertStringContainsString('PHP_BIN="${PHP_BIN:-php}"', $backup);
        $this->assertStringContainsString('"$PHP_BIN" "$ROOT/ops/write-mysql-client-file.php" app', $backup);
        $this->assertStringContainsString('backup_manifest_sha256=%s', $backup);
        $this->assertStringContainsString('backup_manifest_sha256=$BACKUP_MANIFEST_HASH', $deploy);
        $this->assertStringContainsString('backup_manifest_sha256=%s', $restore);
        $this->assertStringContainsString('"$PHP_BIN" "$ROOT/ops/write-mysql-client-file.php" restore', $restore);
        $this->assertStringNotContainsString("\nphp \"\$ROOT/ops/write-mysql-client-file.php\"", $restore);
    }

    public function test_shared_host_preflight_matches_the_locked_php_floor_and_extensions(): void
    {
        $preflight = file_get_contents(base_path('ops/preflight-shared-host.sh'));

        $this->assertStringContainsString('version_compare($version, "8.4.1", "<")', $preflight);
        foreach (['pdo_mysql', 'gd', 'zip', 'intl', 'xmlreader', 'xmlwriter', 'simplexml'] as $extension) {
            $this->assertStringContainsString('"'.$extension.'"', $preflight);
        }
    }

    public function test_orphan_attachment_retention_is_not_scheduled_to_delete_automatically(): void
    {
        $scheduledCommands = collect(app(Schedule::class)->events())
            ->pluck('command')
            ->filter()
            ->values();

        $this->assertFalse($scheduledCommands->contains(fn ($command) => str_contains($command, 'attachments:prune-orphans') && str_contains($command, '--force')
        ));
        $this->assertTrue($scheduledCommands->contains(fn ($command) => str_contains($command, 'private-files:prune-queue')
        ));
    }
}
