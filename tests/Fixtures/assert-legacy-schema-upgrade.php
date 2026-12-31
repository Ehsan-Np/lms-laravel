<?php

use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

require __DIR__.'/../../vendor/autoload.php';

$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

$manifest = storage_path('framework/legacy-schema-fixture.json');
if (! is_file($manifest)) {
    throw new RuntimeException('Legacy fixture manifest is missing.');
}
$ids = json_decode((string) file_get_contents($manifest), true, flags: JSON_THROW_ON_ERROR);
$db = DB::connection();
$assert = static function (bool $condition, string $message): void {
    if (! $condition) {
        throw new RuntimeException($message);
    }
};

$assert(Schema::hasTable('organization_retention_policies'), 'New module tables were not installed.');
$assert($db->table('organizations')->where('id', $ids['organization'])->value('name') === 'CI Legacy Schoolyar', 'Organization data was not preserved.');
$assert($db->table('students')->where('id', $ids['student'])->exists(), 'Student data was not preserved.');
$assert($db->table('exam_attempts')->where('id', $ids['attempt'])->value('status') === 'submitted', 'Exam attempt history was not preserved.');
$assert($db->table('payments')->where('id', $ids['payment'])->value('idempotency_key') === 'ci-legacy-idempotency-key', 'Payment history was not preserved.');
$assert($db->table('attachments')->where('id', $ids['attachment'])->value('disk_path') === 'ci/legacy/document.pdf', 'Attachment metadata was not preserved.');
$assert($db->table('otp_challenges')->where('id', $ids['otp'])->value('user_id') === null, 'Legacy OTP challenge must remain unbound.');
$otpExpiry = strtotime((string) $db->table('otp_challenges')->where('id', $ids['otp'])->value('expires_at'));
$assert($otpExpiry !== false && $otpExpiry <= now()->addSeconds(5)->timestamp, 'Unbound legacy OTP challenge was not invalidated.');
$assert($db->table('lms_migration_modes')->where('migration_name', 'create_lms_schema')->value('mode') === 'legacy_upgrade', 'Upgrade mode was not recorded.');

$studentColumn = collect(Schema::getColumns('exam_attempts'))->firstWhere('name', 'student_id');
$assert((bool) ($studentColumn['nullable'] ?? false), 'Guest exam attempts cannot be stored after upgrade.');
$db->table('exam_attempts')->insert([
    'id' => (string) Str::ulid(),
    'exam_id' => $ids['exam'],
    'student_id' => null,
    'attempt_number' => 1,
    'started_at' => now(),
    'deadline_at' => now()->addHour(),
    'status' => 'in_progress',
    'current_question_index' => 0,
    'review_mode' => false,
    'created_at' => now(),
    'updated_at' => now(),
]);

$paymentIndexes = collect(Schema::getIndexes('payments'));
$assert($paymentIndexes->contains(fn (array $index): bool => $index['unique'] && $index['columns'] === ['organization_id', 'payer_id', 'idempotency_key']), 'Tenant-scoped payment idempotency index is missing.');
$assert(! $paymentIndexes->contains(fn (array $index): bool => $index['unique'] && $index['columns'] === ['idempotency_key']), 'Legacy global payment idempotency index was not removed.');
$foreignKeys = collect(Schema::getForeignKeys('attachments'));
$assert($foreignKeys->contains(fn (array $key): bool => in_array('assignment_submission_id', $key['columns'], true) && $key['foreign_table'] === 'assignment_submissions'), 'Attachment submission relation was not added.');

if (DB::getDriverName() === 'sqlite') {
    $assert($db->select('PRAGMA foreign_key_check') === [], 'Foreign key violations exist after SQLite legacy upgrade.');
}

@unlink($manifest);
echo "Legacy data-preserving schema upgrade assertions passed.\n";
