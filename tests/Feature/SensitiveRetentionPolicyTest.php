<?php

namespace Tests\Feature;

use App\Models\Organization;
use App\Models\OrganizationMembership;
use App\Models\Student;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

class SensitiveRetentionPolicyTest extends TestCase
{
    use RefreshDatabase;

    private function organization(string $name): Organization
    {
        return Organization::create([
            'id' => (string) Str::ulid(), 'name' => $name,
            'slug' => Str::slug($name).'-'.Str::lower(Str::random(8)), 'type' => 'school', 'status' => 'active',
        ]);
    }

    private function user(string $name): User
    {
        return User::create([
            'id' => (string) Str::ulid(), 'name' => $name, 'password' => 'long-test-password',
            'status' => 'active', 'password_change_required' => false,
        ]);
    }

    private function membership(Organization $organization, User $user, string $role): void
    {
        OrganizationMembership::create([
            'id' => (string) Str::ulid(), 'organization_id' => $organization->id,
            'user_id' => $user->id, 'role_key' => $role, 'permissions' => [], 'status' => 'active',
        ]);
    }

    private function headers(Organization $organization, string $role = 'school_manager'): array
    {
        return ['X-Organization-ID' => $organization->id, 'X-Organization-Role' => $role];
    }

    private function disciplinaryRecord(Organization $organization, Student $student, string $date): string
    {
        $id = (string) Str::ulid();
        DB::table('disciplinary_records')->insert([
            'id' => $id,
            'organization_id' => $organization->id,
            'student_id' => $student->id,
            'incident_date' => $date,
            'category' => 'conduct',
            'summary' => 'Sensitive retention test record',
            'details' => 'Test content only',
            'action_taken' => null,
            'status' => 'closed',
            'follow_up_on' => null,
            'archived_at' => null,
            'archived_by' => null,
            'archive_reason' => null,
            'created_by' => null,
            'updated_by' => null,
            'created_at' => now()->subDays(60),
            'updated_at' => now()->subDays(60),
        ]);

        return $id;
    }

    private function student(Organization $organization, string $number): Student
    {
        return Student::create([
            'id' => (string) Str::ulid(), 'organization_id' => $organization->id,
            'student_number' => $number, 'first_name' => 'Test', 'last_name' => 'Student '.$number,
            'grade' => 'grade-7', 'registration_status' => 'active',
        ]);
    }

    public function test_sensitive_retention_approval_and_dry_run_never_delete_and_manual_only_is_not_scheduled(): void
    {
        $organization = $this->organization('Sensitive retention school');
        $proposer = $this->user('Policy proposer');
        $reviewer = $this->user('Independent reviewer');
        $this->membership($organization, $proposer, 'school_manager');
        $this->membership($organization, $reviewer, 'organization_admin');
        $headers = $this->headers($organization);
        $student = $this->student($organization, 'SENS-1');
        $recordId = $this->disciplinaryRecord($organization, $student, now()->subDays(60)->toDateString());

        $this->actingAs($proposer)->withHeaders($headers)->getJson('/api/admin/privacy/sensitive-retention')
            ->assertOk()->assertJsonPath('purge_enabled', false);
        $proposal = $this->actingAs($proposer)->withHeaders($headers)->postJson('/api/admin/privacy/sensitive-retention/proposals', [
            'category' => 'disciplinary',
            'retention_days' => 30,
            'retention_anchor' => 'incident_date',
            'decision_note' => 'School-approved manual review policy',
        ])->assertCreated()->assertJsonPath('policy.status', 'pending')->assertJsonPath('purge_enabled', false);
        $policyId = (string) $proposal->json('policy.id');

        $this->actingAs($proposer)->withHeaders($headers)->patchJson('/api/admin/privacy/sensitive-retention/'.$policyId.'/decision', [
            'decision' => 'approve', 'decision_note' => 'Cannot approve own proposal',
        ])->assertForbidden();

        $this->actingAs($reviewer)->withHeaders($this->headers($organization, 'organization_admin'))->patchJson('/api/admin/privacy/sensitive-retention/'.$policyId.'/decision', [
            'decision' => 'approve', 'decision_note' => 'Independent school-level approval',
        ])->assertOk()->assertJsonPath('policy.status', 'approved')->assertJsonPath('purge_enabled', false);
        $this->assertDatabaseHas('disciplinary_records', ['id' => $recordId]);

        $this->actingAs($proposer)->withHeaders($headers)->postJson('/api/admin/privacy/sensitive-retention/dry-run')
            ->assertOk()->assertJsonPath('purge_enabled', false)
            ->assertJsonPath('data.1.category', 'disciplinary')
            ->assertJsonPath('data.1.eligible_count', 1)
            ->assertJsonPath('data.1.action', 'dry_run_only_no_deletion');
        $this->assertDatabaseHas('disciplinary_records', ['id' => $recordId]);

        DB::table('organization_retention_policies')->insert([
            'id' => (string) Str::ulid(),
            'organization_id' => $organization->id,
            'family_documents_days' => 30,
            'deleted_messages_days' => 30,
            'approved_for_permanent_deletion' => true,
            'updated_by' => $proposer->id,
            'approved_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $familyId = (string) Str::ulid();
        DB::table('families')->insert([
            'id' => $familyId, 'title' => 'Retention test family', 'created_by' => $proposer->id,
            'registration_status' => 'approved', 'organization_id' => $organization->id,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $documentIds = [];
        foreach (['support', 'insurance', 'identity'] as $documentType) {
            $documentId = (string) Str::ulid();
            $documentIds[$documentType] = $documentId;
            DB::table('family_documents')->insert([
                'id' => $documentId, 'organization_id' => $organization->id, 'family_id' => $familyId,
                'student_id' => $student->id, 'uploaded_by' => $proposer->id, 'document_type' => $documentType,
                'disk_path' => 'retention-test/'.$documentId.'.bin', 'original_name' => 'fixture.pdf',
                'mime_type' => 'application/pdf', 'size_bytes' => 10, 'review_status' => 'pending',
                'review_note' => null, 'reviewed_by' => null, 'reviewed_at' => null, 'retention_hold_until' => null,
                'created_at' => now()->subDays(60), 'updated_at' => now()->subDays(60), 'deleted_at' => now()->subDays(60),
            ]);
        }
        $studentConversationId = (string) Str::ulid();
        $genericConversationId = (string) Str::ulid();
        foreach ([[$studentConversationId, $student->id], [$genericConversationId, null]] as [$conversationId, $linkedStudentId]) {
            DB::table('conversations')->insert([
                'id' => $conversationId, 'organization_id' => $organization->id, 'type' => 'direct',
                'title' => null, 'student_id' => $linkedStudentId, 'classroom_id' => null,
                'created_by' => $proposer->id, 'is_locked' => false, 'created_at' => now()->subDays(60),
                'updated_at' => now()->subDays(60), 'deleted_at' => null,
            ]);
        }
        $studentMessageId = (string) Str::ulid();
        $genericMessageId = (string) Str::ulid();
        foreach ([[$studentMessageId, $studentConversationId], [$genericMessageId, $genericConversationId]] as [$messageId, $conversationId]) {
            DB::table('messages')->insert([
                'id' => $messageId, 'conversation_id' => $conversationId, 'sender_id' => $proposer->id,
                'body' => 'Retention test message', 'attachments' => null, 'status' => 'sent', 'edited_at' => null,
                'deleted_at' => now()->subDays(60), 'retention_hold_until' => null,
                'created_at' => now()->subDays(60), 'updated_at' => now()->subDays(60),
            ]);
        }

        $this->artisan('privacy:retention --execute --confirm=PRIVACY-RETENTION-EXECUTION')->assertExitCode(0);
        $this->assertDatabaseHas('family_documents', ['id' => $documentIds['support']]);
        $this->assertDatabaseHas('family_documents', ['id' => $documentIds['insurance']]);
        $this->assertDatabaseMissing('family_documents', ['id' => $documentIds['identity']]);
        $this->assertDatabaseHas('messages', ['id' => $studentMessageId]);
        $this->assertDatabaseMissing('messages', ['id' => $genericMessageId]);
        $this->assertDatabaseHas('disciplinary_records', ['id' => $recordId]);
        $this->assertDatabaseHas('students', ['id' => $student->id]);

        $this->actingAs($proposer)->withHeaders($headers)->postJson('/api/admin/privacy/sensitive-retention/holds', [
            'category' => 'disciplinary', 'record_id' => $recordId, 'reason' => 'Keep record for active review',
        ])->assertCreated()->assertJsonPath('status', 'active');
        $storedReason = DB::table('sensitive_retention_holds')->where('record_id', $recordId)->value('reason');
        $this->assertNotSame('Keep record for active review', $storedReason);
        $this->assertSame('Keep record for active review', Crypt::decryptString($storedReason));

        $this->actingAs($proposer)->withHeaders($headers)->getJson('/api/admin/privacy/sensitive-retention')
            ->assertOk()->assertJsonPath('active_holds', 1)
            ->assertJsonPath('holds.data.0.reason', 'Keep record for active review');
        $this->actingAs($proposer)->withHeaders($headers)->postJson('/api/admin/privacy/sensitive-retention/dry-run')
            ->assertOk()->assertJsonPath('data.1.eligible_count', 0)
            ->assertJsonPath('data.1.legal_holds_excluded', 1);
        $this->assertDatabaseHas('disciplinary_records', ['id' => $recordId]);

        $consoleRoutes = (string) file_get_contents(base_path('routes/console.php'));
        $this->assertStringNotContainsString("Schedule::command('privacy:retention", $consoleRoutes);
        $this->assertStringNotContainsString("Schedule::command('attachments:prune-orphans --force", $consoleRoutes);
    }

    public function test_sensitive_retention_management_is_manager_only_and_hold_is_tenant_scoped(): void
    {
        $first = $this->organization('First retention school');
        $second = $this->organization('Second retention school');
        $manager = $this->user('First school manager');
        $staff = $this->user('Regular staff');
        $this->membership($first, $manager, 'school_manager');
        $this->membership($first, $staff, 'staff');
        $foreignStudent = $this->student($second, 'FOREIGN-1');
        $foreignRecord = $this->disciplinaryRecord($second, $foreignStudent, now()->subDays(60)->toDateString());

        $this->actingAs($staff)->withHeaders($this->headers($first, 'staff'))->getJson('/api/admin/privacy/sensitive-retention')->assertForbidden();
        $this->actingAs($manager)->withHeaders($this->headers($first))->postJson('/api/admin/privacy/sensitive-retention/holds', [
            'category' => 'disciplinary', 'record_id' => $foreignRecord, 'reason' => 'Cross tenant hold must fail',
        ])->assertNotFound();
        $this->assertDatabaseMissing('sensitive_retention_holds', ['record_id' => $foreignRecord]);
    }
}
