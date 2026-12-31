<?php

use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

require __DIR__.'/../../vendor/autoload.php';

$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

$db = DB::connection();
$now = now();
$ids = [
    'organization' => (string) Str::ulid(),
    'user' => (string) Str::ulid(),
    'student' => (string) Str::ulid(),
    'exam' => (string) Str::ulid(),
    'attempt' => (string) Str::ulid(),
    'invoice' => (string) Str::ulid(),
    'payment' => (string) Str::ulid(),
    'attachment' => (string) Str::ulid(),
    'otp' => (string) Str::ulid(),
];
$db->table('organizations')->insert([
    'id' => $ids['organization'], 'name' => 'CI Legacy Schoolyar', 'slug' => 'ci-legacy-schoolyar',
    'type' => 'school', 'status' => 'active', 'created_at' => $now, 'updated_at' => $now,
]);
$db->table('users')->insert([
    'id' => $ids['user'], 'name' => 'Legacy CI Manager', 'password' => 'not-a-login-fixture',
    'status' => 'active', 'created_at' => $now, 'updated_at' => $now,
]);
$db->table('students')->insert([
    'id' => $ids['student'], 'organization_id' => $ids['organization'], 'first_name' => 'Legacy',
    'last_name' => 'Learner', 'registration_status' => 'approved', 'created_at' => $now, 'updated_at' => $now,
]);
$db->table('student_enrollments')->insert([
    'id' => (string) Str::ulid(), 'organization_id' => $ids['organization'], 'student_id' => $ids['student'],
    'academic_year' => '2025-2026', 'grade' => '6', 'class_name' => 'A', 'created_at' => $now, 'updated_at' => $now,
]);
$db->table('exams')->insert([
    'id' => $ids['exam'], 'organization_id' => $ids['organization'], 'created_by' => $ids['user'],
    'title' => 'Legacy assessment', 'duration_seconds' => 1800, 'created_at' => $now, 'updated_at' => $now,
]);
$db->table('exam_attempts')->insert([
    'id' => $ids['attempt'], 'exam_id' => $ids['exam'], 'student_id' => $ids['student'],
    'attempt_number' => 1, 'started_at' => $now, 'deadline_at' => $now->copy()->addHour(),
    'status' => 'submitted', 'created_at' => $now, 'updated_at' => $now,
]);
$db->table('invoices')->insert([
    'id' => $ids['invoice'], 'organization_id' => $ids['organization'], 'student_id' => $ids['student'],
    'number' => 'CI-LEGACY-INVOICE-1', 'title' => 'Legacy invoice', 'amount_rial' => 25000,
    'paid_rial' => 0, 'status' => 'unpaid', 'created_at' => $now, 'updated_at' => $now,
]);
$db->table('payments')->insert([
    'id' => $ids['payment'], 'organization_id' => $ids['organization'], 'invoice_id' => $ids['invoice'],
    'payer_id' => $ids['user'], 'provider' => 'zibal', 'amount_rial' => 25000,
    'status' => 'pending', 'idempotency_key' => 'ci-legacy-idempotency-key', 'created_at' => $now, 'updated_at' => $now,
]);
$db->table('attachments')->insert([
    'id' => $ids['attachment'], 'organization_id' => $ids['organization'], 'uploader_id' => $ids['user'],
    'disk_path' => 'ci/legacy/document.pdf', 'original_name' => 'document.pdf', 'mime_type' => 'application/pdf',
    'size_bytes' => 123, 'created_at' => $now, 'updated_at' => $now,
]);
$db->table('otp_challenges')->insert([
    'id' => $ids['otp'], 'phone' => '09120000001', 'purpose' => 'login', 'code_hash' => str_repeat('a', 64),
    'attempts' => 0, 'expires_at' => now()->addYears(5), 'created_at' => $now, 'updated_at' => $now,
]);
$db->table('audit_events')->insert([
    'id' => (string) Str::ulid(), 'organization_id' => $ids['organization'], 'event_key' => 'legacy.fixture_created',
    'occurred_at' => $now,
]);
file_put_contents(storage_path('framework/legacy-schema-fixture.json'), json_encode($ids, JSON_THROW_ON_ERROR));
echo "Legacy migration fixture rows seeded.\n";
