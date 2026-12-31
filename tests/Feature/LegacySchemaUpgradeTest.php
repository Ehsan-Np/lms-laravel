<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use RuntimeException;
use Tests\TestCase;

class LegacySchemaUpgradeTest extends TestCase
{
    public function test_original_schoolyar_migration_lineage_upgrades_idempotently_without_losing_rows(): void
    {
        $originalDefault = config('database.default');
        $database = storage_path('framework/legacy-upgrade-'.Str::uuid().'.sqlite');
        touch($database);
        config(['database.connections.legacy_upgrade_test' => [
            'driver' => 'sqlite',
            'database' => $database,
            'prefix' => '',
            'foreign_key_constraints' => true,
        ]]);
        config(['database.default' => 'legacy_upgrade_test']);
        DB::purge('legacy_upgrade_test');

        try {
            $this->artisan('migrate:fresh', [
                '--path' => base_path('tests/Fixtures/LegacyMigrations'),
                '--realpath' => true,
                '--force' => true,
                '--no-interaction' => true,
            ])->assertExitCode(0);

            $orgId = (string) Str::ulid();
            $userId = (string) Str::ulid();
            $studentId = (string) Str::ulid();
            $examId = (string) Str::ulid();
            $attemptId = (string) Str::ulid();
            $invoiceId = (string) Str::ulid();
            $paymentId = (string) Str::ulid();
            $attachmentId = (string) Str::ulid();
            $otpId = (string) Str::ulid();
            $now = now();
            $db = DB::connection('legacy_upgrade_test');

            $db->table('organizations')->insert([
                'id' => $orgId,
                'name' => 'Legacy Migration Fixture',
                'slug' => 'legacy-migration-fixture',
                'type' => 'school',
                'status' => 'active',
                'created_at' => $now,
                'updated_at' => $now,
            ]);
            $db->table('users')->insert([
                'id' => $userId,
                'name' => 'Legacy manager',
                'password' => 'hashed-fixture-password',
                'status' => 'active',
                'created_at' => $now,
                'updated_at' => $now,
            ]);
            $db->table('students')->insert([
                'id' => $studentId,
                'organization_id' => $orgId,
                'first_name' => 'Legacy',
                'last_name' => 'Student',
                'registration_status' => 'approved',
                'created_at' => $now,
                'updated_at' => $now,
            ]);
            $db->table('student_enrollments')->insert([
                'id' => (string) Str::ulid(),
                'organization_id' => $orgId,
                'student_id' => $studentId,
                'academic_year' => '2025-2026',
                'grade' => '6',
                'class_name' => 'A',
                'created_at' => $now,
                'updated_at' => $now,
            ]);
            $db->table('exams')->insert([
                'id' => $examId,
                'organization_id' => $orgId,
                'created_by' => $userId,
                'title' => 'Legacy exam',
                'duration_seconds' => 1800,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
            $db->table('exam_attempts')->insert([
                'id' => $attemptId,
                'exam_id' => $examId,
                'student_id' => $studentId,
                'attempt_number' => 1,
                'started_at' => $now,
                'deadline_at' => $now->copy()->addHour(),
                'status' => 'submitted',
                'created_at' => $now,
                'updated_at' => $now,
            ]);
            $db->table('invoices')->insert([
                'id' => $invoiceId,
                'organization_id' => $orgId,
                'student_id' => $studentId,
                'number' => 'LEGACY-INV-1',
                'title' => 'Legacy fee',
                'amount_rial' => 25000,
                'paid_rial' => 0,
                'status' => 'unpaid',
                'created_at' => $now,
                'updated_at' => $now,
            ]);
            $db->table('payments')->insert([
                'id' => $paymentId,
                'organization_id' => $orgId,
                'invoice_id' => $invoiceId,
                'payer_id' => $userId,
                'provider' => 'zibal',
                'amount_rial' => 25000,
                'status' => 'pending',
                'idempotency_key' => 'legacy-idempotency-key-01',
                'created_at' => $now,
                'updated_at' => $now,
            ]);
            $db->table('attachments')->insert([
                'id' => $attachmentId,
                'organization_id' => $orgId,
                'uploader_id' => $userId,
                'disk_path' => 'legacy/private/document.pdf',
                'original_name' => 'document.pdf',
                'mime_type' => 'application/pdf',
                'size_bytes' => 123,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
            $db->table('otp_challenges')->insert([
                'id' => $otpId,
                'phone' => '09120000001',
                'purpose' => 'login',
                'code_hash' => str_repeat('a', 64),
                'attempts' => 0,
                'expires_at' => now()->addYears(5),
                'created_at' => $now,
                'updated_at' => $now,
            ]);

            $this->artisan('migrate', [
                '--path' => base_path('database/migrations'),
                '--realpath' => true,
                '--force' => true,
                '--no-interaction' => true,
            ])->assertExitCode(0);

            $this->assertSame('Legacy Migration Fixture', $db->table('organizations')->where('id', $orgId)->value('name'));
            $this->assertSame('submitted', $db->table('exam_attempts')->where('id', $attemptId)->value('status'));
            $this->assertSame(25000, (int) $db->table('payments')->where('id', $paymentId)->value('amount_rial'));
            $this->assertSame('legacy/private/document.pdf', $db->table('attachments')->where('id', $attachmentId)->value('disk_path'));
            $this->assertNull($db->table('otp_challenges')->where('id', $otpId)->value('user_id'));
            $this->assertLessThanOrEqual(now()->timestamp, strtotime((string) $db->table('otp_challenges')->where('id', $otpId)->value('expires_at')));
            $this->assertSame('legacy_upgrade', $db->table('lms_migration_modes')->where('migration_name', 'create_lms_schema')->value('mode'));

            $studentColumn = collect(Schema::connection('legacy_upgrade_test')->getColumns('exam_attempts'))->firstWhere('name', 'student_id');
            $this->assertTrue($studentColumn['nullable'], 'Guest exam attempts require the student foreign key to be nullable.');
            $db->table('exam_attempts')->insert([
                'id' => (string) Str::ulid(),
                'exam_id' => $examId,
                'student_id' => null,
                'attempt_number' => 1,
                'started_at' => $now,
                'deadline_at' => $now->copy()->addHour(),
                'status' => 'in_progress',
                'current_question_index' => 0,
                'review_mode' => false,
                'created_at' => $now,
                'updated_at' => $now,
            ]);

            $indexes = collect(Schema::connection('legacy_upgrade_test')->getIndexes('payments'));
            $this->assertTrue($indexes->contains(fn (array $index): bool => $index['unique'] && $index['columns'] === ['organization_id', 'payer_id', 'idempotency_key']));
            $this->assertFalse($indexes->contains(fn (array $index): bool => $index['unique'] && $index['columns'] === ['idempotency_key']));
            $this->assertSame([], $db->select('PRAGMA foreign_key_check'));

            $baseline = require database_path('migrations/create_lms_schema.php');
            $baseline->up();
            $this->assertSame('Legacy Migration Fixture', $db->table('organizations')->where('id', $orgId)->value('name'), 'Re-running the recognized legacy upgrade must preserve data.');

            try {
                $fontMigration = require database_path('migrations/create_system_font_tables.php');
                $fontMigration->down();
                $this->fail('Rolling back an adopted legacy schema must require restoring its pre-upgrade backup.');
            } catch (RuntimeException $exception) {
                $this->assertStringContainsString('restore the pre-upgrade backup', $exception->getMessage());
            }
            $this->assertTrue(Schema::connection('legacy_upgrade_test')->hasTable('system_font_settings'));
            $this->assertSame('Legacy Migration Fixture', $db->table('organizations')->where('id', $orgId)->value('name'));
        } finally {
            DB::purge('legacy_upgrade_test');
            config(['database.default' => $originalDefault]);
            @unlink($database);
            @unlink($database.'-wal');
            @unlink($database.'-shm');
        }
    }
}
