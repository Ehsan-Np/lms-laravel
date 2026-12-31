<?php

namespace Tests\Feature;

use App\Models\BotConnection;
use App\Models\Family;
use App\Models\FamilyAppeal;
use App\Models\FamilyChangeRequest;
use App\Models\FamilyDocument;
use App\Models\FamilyGuardian;
use App\Models\Organization;
use App\Models\OrganizationMembership;
use App\Models\Student;
use App\Models\User;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Mockery;
use Tests\TestCase;

class FamilyWorkflowTest extends TestCase
{
    use RefreshDatabase;

    private function user(string $name): User
    {
        return User::create(['id' => (string) Str::ulid(), 'name' => $name, 'password' => 'long-test-password', 'status' => 'active', 'password_change_required' => false]);
    }

    private function fixture(string $familyStatus = 'approved'): array
    {
        $organization = Organization::create(['id' => (string) Str::ulid(), 'name' => 'Family workflows', 'slug' => 'family-flow-'.Str::lower(Str::random(7)), 'type' => 'school', 'status' => 'active']);
        $guardian = $this->user('Family owner');
        $manager = $this->user('School manager');
        OrganizationMembership::create(['id' => (string) Str::ulid(), 'organization_id' => $organization->id, 'user_id' => $guardian->id, 'role_key' => 'guardian', 'permissions' => [], 'status' => 'active']);
        OrganizationMembership::create(['id' => (string) Str::ulid(), 'organization_id' => $organization->id, 'user_id' => $manager->id, 'role_key' => 'school_manager', 'permissions' => [], 'status' => 'active']);
        $family = Family::create(['id' => (string) Str::ulid(), 'organization_id' => $organization->id, 'created_by' => $guardian->id, 'title' => 'Family', 'registration_status' => $familyStatus, 'rejection_reason' => $familyStatus === 'changes_requested' ? 'Please correct the record' : null]);
        FamilyGuardian::create(['id' => (string) Str::ulid(), 'family_id' => $family->id, 'user_id' => $guardian->id, 'name' => 'Family owner', 'relationship' => 'mother', 'is_primary' => true, 'is_deceased' => false, 'verification_status' => 'otp_verified']);
        BotConnection::create(['id' => (string) Str::ulid(), 'organization_id' => $organization->id, 'user_id' => $guardian->id, 'platform' => 'telegram', 'external_chat_id' => 'chat-'.Str::random(8), 'status' => 'active', 'connected_at' => now()]);
        $student = Student::create(['id' => (string) Str::ulid(), 'organization_id' => $organization->id, 'family_id' => $family->id, 'student_number' => 'FW-1', 'first_name' => 'Sam', 'last_name' => 'Learner', 'birth_date' => '2015-01-01', 'grade' => 'grade-4', 'gender' => 'other', 'registration_status' => 'active']);

        return [$organization, $guardian, $manager, $family, $student];
    }

    public function test_family_documents_are_private_owner_scoped_and_reviewed_with_audit(): void
    {
        Storage::fake('private');
        [$org,$guardian,$manager,$family,$student] = $this->fixture();
        $guardianHeaders = ['X-Organization-ID' => $org->id, 'X-Organization-Role' => 'guardian'];
        $managerHeaders = ['X-Organization-ID' => $org->id, 'X-Organization-Role' => 'school_manager'];
        $upload = UploadedFile::fake()->create('identity.pdf', 120, 'application/pdf');
        $created = $this->actingAs($guardian)->withHeaders($guardianHeaders)->post('/api/family/registration/'.$family->id.'/documents', ['document_type' => 'identity', 'student_id' => $student->id, 'file' => $upload])->assertCreated()->assertJsonPath('document.review_status', 'pending');
        $document = FamilyDocument::where('family_id', $family->id)->firstOrFail();
        Storage::disk('private')->assertExists($document->disk_path);
        $this->actingAs($guardian)->withHeaders($guardianHeaders)->getJson('/api/family/registration/'.$family->id.'/documents')->assertOk()->assertJsonPath('data.0.id', $document->id)->assertJsonMissingPath('data.0.disk_path');
        $this->actingAs($manager)->withHeaders($managerHeaders)->get('/api/family/registration/'.$family->id.'/documents/'.$document->id.'/download')->assertOk()->assertHeader('Cache-Control', 'max-age=0, no-store, private');
        $this->actingAs($manager)->withHeaders($managerHeaders)->patchJson('/api/admin/family-documents/'.$document->id, ['status' => 'accepted', 'note' => 'Identity verified'])->assertOk()->assertJsonPath('document.review_status', 'accepted');
        $this->assertDatabaseHas('family_documents', ['id' => $document->id, 'review_status' => 'accepted']);
        $this->assertSame('Identity verified', $document->fresh()->review_note);
        $this->assertDatabaseHas('audit_events', ['organization_id' => $org->id, 'event_key' => 'family.document_uploaded']);
        $this->assertDatabaseHas('audit_events', ['organization_id' => $org->id, 'event_key' => 'family.document_reviewed']);
    }

    public function test_family_document_deletion_removes_the_private_file_and_clears_its_durable_prune_entry(): void
    {
        Storage::fake('private');
        [$org,$guardian,,$family] = $this->fixture('approved');
        $path = 'family-documents/'.$org->id.'/'.$family->id.'/delete-me.pdf';
        Storage::disk('private')->put($path, 'encrypted-document');
        $document = FamilyDocument::create(['id' => (string) Str::ulid(), 'organization_id' => $org->id, 'family_id' => $family->id, 'student_id' => null, 'uploaded_by' => $guardian->id, 'document_type' => 'identity', 'disk_path' => $path, 'original_name' => 'delete-me.pdf', 'mime_type' => 'application/pdf', 'size_bytes' => 100, 'review_status' => 'pending']);
        $this->actingAs($guardian)->withHeaders(['X-Organization-ID' => $org->id, 'X-Organization-Role' => 'guardian'])->deleteJson('/api/family/registration/'.$family->id.'/documents/'.$document->id)->assertOk()->assertJsonPath('deleted', true)->assertJsonPath('file_cleanup', 'complete');
        $this->assertSoftDeleted('family_documents', ['id' => $document->id]);
        Storage::disk('private')->assertMissing($path);
        $this->assertDatabaseMissing('attachment_prune_queue', ['attachment_id' => $document->id]);
        $this->assertDatabaseHas('audit_events', ['organization_id' => $org->id, 'event_key' => 'family.document_deleted', 'subject_id' => $document->id]);
    }

    public function test_family_document_file_deletion_failure_remains_in_the_durable_retry_queue(): void
    {
        Storage::fake('private');
        [$org,$guardian,,$family] = $this->fixture('approved');
        $path = 'family-documents/'.$org->id.'/'.$family->id.'/retry-me.pdf';
        Storage::disk('private')->put($path, 'encrypted-document');
        $document = FamilyDocument::create(['id' => (string) Str::ulid(), 'organization_id' => $org->id, 'family_id' => $family->id, 'student_id' => null, 'uploaded_by' => $guardian->id, 'document_type' => 'identity', 'disk_path' => $path, 'original_name' => 'retry-me.pdf', 'mime_type' => 'application/pdf', 'size_bytes' => 100, 'review_status' => 'pending']);
        $disk = Mockery::mock(FilesystemAdapter::class);
        $disk->shouldReceive('exists')->once()->with($path)->andReturn(true);
        $disk->shouldReceive('delete')->once()->with($path)->andReturn(false);
        Storage::shouldReceive('disk')->once()->with('private')->andReturn($disk);
        $this->actingAs($guardian)->withHeaders(['X-Organization-ID' => $org->id, 'X-Organization-Role' => 'guardian'])->deleteJson('/api/family/registration/'.$family->id.'/documents/'.$document->id)->assertOk()->assertJsonPath('deleted', true)->assertJsonPath('file_cleanup', 'queued');
        $this->assertSoftDeleted('family_documents', ['id' => $document->id]);
        $this->assertDatabaseHas('attachment_prune_queue', ['attachment_id' => $document->id, 'disk_path' => $path, 'attempts' => 0]);
    }

    public function test_document_review_rejects_a_selected_tenant_document_linked_to_a_foreign_family(): void
    {
        [$selected,$guardian,$manager] = $this->fixture();
        $foreign = Organization::create(['id' => (string) Str::ulid(), 'name' => 'Foreign document family', 'slug' => 'foreign-document-'.Str::lower(Str::random(7)), 'type' => 'school', 'status' => 'active']);
        $foreignFamily = Family::create(['id' => (string) Str::ulid(), 'organization_id' => $foreign->id, 'created_by' => $guardian->id, 'title' => 'Foreign linked family', 'registration_status' => 'pending']);
        $document = FamilyDocument::create(['id' => (string) Str::ulid(), 'organization_id' => $selected->id, 'family_id' => $foreignFamily->id, 'student_id' => null, 'uploaded_by' => $guardian->id, 'document_type' => 'identity', 'disk_path' => 'family-documents/invalid-cross-link.pdf', 'original_name' => 'mislinked.pdf', 'mime_type' => 'application/pdf', 'size_bytes' => 100, 'review_status' => 'pending']);
        $headers = ['X-Organization-ID' => $selected->id, 'X-Organization-Role' => 'school_manager'];
        $this->actingAs($manager)->withHeaders($headers)->getJson('/api/admin/family-documents?status=pending')->assertOk()->assertJsonCount(0, 'data');
        $this->actingAs($manager)->withHeaders($headers)->patchJson('/api/admin/family-documents/'.$document->id, ['status' => 'accepted', 'note' => 'Must not review foreign family'])->assertNotFound();
        $this->assertDatabaseHas('family_documents', ['id' => $document->id, 'organization_id' => $selected->id, 'family_id' => $foreignFamily->id, 'review_status' => 'pending', 'reviewed_by' => null]);
        $this->assertDatabaseMissing('audit_events', ['organization_id' => $selected->id, 'event_key' => 'family.document_reviewed', 'subject_id' => $document->id]);
    }

    public function test_family_document_list_and_review_ignore_a_foreign_student_link(): void
    {
        [$selected,$guardian,$manager,$family] = $this->fixture('approved');
        $foreign = Organization::create(['id' => (string) Str::ulid(), 'name' => 'Foreign student document tenant', 'slug' => 'foreign-student-doc-'.Str::lower(Str::random(7)), 'type' => 'school', 'status' => 'active']);
        $foreignFamily = Family::create(['id' => (string) Str::ulid(), 'organization_id' => $foreign->id, 'created_by' => $guardian->id, 'title' => 'Other family', 'registration_status' => 'approved']);
        $foreignStudent = Student::create(['id' => (string) Str::ulid(), 'organization_id' => $foreign->id, 'family_id' => $foreignFamily->id, 'student_number' => 'FOREIGN-DOCUMENT-STUDENT', 'first_name' => 'Foreign', 'last_name' => 'Student', 'registration_status' => 'active']);
        $document = FamilyDocument::create(['id' => (string) Str::ulid(), 'organization_id' => $selected->id, 'family_id' => $family->id, 'student_id' => $foreignStudent->id, 'uploaded_by' => $guardian->id, 'document_type' => 'identity', 'disk_path' => 'family-documents/invalid-student-link.pdf', 'original_name' => 'foreign-student.pdf', 'mime_type' => 'application/pdf', 'size_bytes' => 90, 'review_status' => 'pending']);
        $guardianHeaders = ['X-Organization-ID' => $selected->id, 'X-Organization-Role' => 'guardian'];
        $managerHeaders = ['X-Organization-ID' => $selected->id, 'X-Organization-Role' => 'school_manager'];
        $this->actingAs($guardian)->withHeaders($guardianHeaders)->getJson('/api/family/registration/'.$family->id.'/documents')->assertOk()->assertJsonCount(0, 'data')->assertJsonMissing(['student_name' => 'Foreign Student']);
        $this->actingAs($manager)->withHeaders($managerHeaders)->getJson('/api/admin/family-documents?status=pending')->assertOk()->assertJsonCount(0, 'data')->assertJsonMissing(['original_name' => 'foreign-student.pdf']);
        $this->actingAs($manager)->withHeaders($managerHeaders)->patchJson('/api/admin/family-documents/'.$document->id, ['status' => 'accepted', 'note' => 'Must not update foreign student link'])->assertNotFound();
        $this->assertDatabaseHas('family_documents', ['id' => $document->id, 'review_status' => 'pending', 'reviewed_by' => null]);
    }

    public function test_my_registration_hides_workflow_records_linked_to_another_organization(): void
    {
        [$selected,$guardian,,$family] = $this->fixture('approved');
        $foreign = Organization::create(['id' => (string) Str::ulid(), 'name' => 'Foreign workflow records', 'slug' => 'foreign-workflow-'.Str::lower(Str::random(7)), 'type' => 'school', 'status' => 'active']);
        $appeal = FamilyAppeal::create(['id' => (string) Str::ulid(), 'organization_id' => $foreign->id, 'family_id' => $family->id, 'submitted_by' => $guardian->id, 'reason' => 'Foreign appeal content must not leak', 'status' => 'open']);
        $change = FamilyChangeRequest::create(['id' => (string) Str::ulid(), 'organization_id' => $foreign->id, 'family_id' => $family->id, 'submitted_by' => $guardian->id, 'reason' => 'Foreign change content must not leak', 'proposed_changes' => ['private' => 'foreign-data'], 'status' => 'pending']);
        $document = FamilyDocument::create(['id' => (string) Str::ulid(), 'organization_id' => $foreign->id, 'family_id' => $family->id, 'student_id' => null, 'uploaded_by' => $guardian->id, 'document_type' => 'identity', 'disk_path' => 'foreign/workflow-document.pdf', 'original_name' => 'foreign-workflow-document.pdf', 'mime_type' => 'application/pdf', 'size_bytes' => 50, 'review_status' => 'pending']);
        $headers = ['X-Organization-ID' => $selected->id, 'X-Organization-Role' => 'guardian'];
        $this->actingAs($guardian)->withHeaders($headers)->getJson('/api/family/registration')->assertOk()->assertJsonCount(1, 'data')->assertJsonMissing(['reason' => 'Foreign appeal content must not leak'])->assertJsonMissing(['reason' => 'Foreign change content must not leak'])->assertJsonMissing(['id' => $document->id])->assertJsonMissing(['original_name' => 'foreign-workflow-document.pdf']);
        $this->assertDatabaseHas('family_appeals', ['id' => $appeal->id, 'organization_id' => $foreign->id, 'status' => 'open']);
        $this->assertDatabaseHas('family_change_requests', ['id' => $change->id, 'organization_id' => $foreign->id, 'status' => 'pending']);
    }

    public function test_appeal_and_family_change_queues_ignore_records_linked_to_foreign_families(): void
    {
        [$selected,$guardian,$manager] = $this->fixture('approved');
        $foreign = Organization::create(['id' => (string) Str::ulid(), 'name' => 'Foreign appeal family', 'slug' => 'foreign-appeal-'.Str::lower(Str::random(7)), 'type' => 'school', 'status' => 'active']);
        $foreignFamily = Family::create(['id' => (string) Str::ulid(), 'organization_id' => $foreign->id, 'created_by' => $guardian->id, 'title' => 'Foreign private family', 'registration_status' => 'changes_requested']);
        $appeal = FamilyAppeal::create(['id' => (string) Str::ulid(), 'organization_id' => $selected->id, 'family_id' => $foreignFamily->id, 'submitted_by' => $guardian->id, 'reason' => 'Foreign family appeal reason must not leak', 'status' => 'open']);
        $change = FamilyChangeRequest::create(['id' => (string) Str::ulid(), 'organization_id' => $selected->id, 'family_id' => $foreignFamily->id, 'submitted_by' => $guardian->id, 'reason' => 'Foreign family change reason must not leak', 'proposed_changes' => ['students' => []], 'status' => 'pending']);
        $headers = ['X-Organization-ID' => $selected->id, 'X-Organization-Role' => 'school_manager'];
        $this->actingAs($manager)->withHeaders($headers)->getJson('/api/admin/family-appeals?status=active')->assertOk()->assertJsonCount(0, 'data')->assertJsonMissing(['title' => 'Foreign private family']);
        $this->actingAs($manager)->withHeaders($headers)->getJson('/api/admin/family-change-requests?status=pending')->assertOk()->assertJsonCount(0, 'data')->assertJsonMissing(['title' => 'Foreign private family']);
        $this->actingAs($manager)->withHeaders($headers)->patchJson('/api/admin/family-appeals/'.$appeal->id, ['status' => 'rejected', 'resolution_note' => 'Do not mutate'])->assertNotFound();
        $this->actingAs($manager)->withHeaders($headers)->patchJson('/api/admin/family-change-requests/'.$change->id, ['status' => 'rejected', 'review_note' => 'Do not mutate'])->assertNotFound();
        $this->assertDatabaseHas('family_appeals', ['id' => $appeal->id, 'organization_id' => $selected->id, 'family_id' => $foreignFamily->id, 'status' => 'open']);
        $this->assertDatabaseHas('family_change_requests', ['id' => $change->id, 'organization_id' => $selected->id, 'family_id' => $foreignFamily->id, 'status' => 'pending']);
    }

    public function test_staff_document_queue_includes_new_documents_for_already_approved_families(): void
    {
        Storage::fake('private');
        [$org,$guardian,$manager,$family,$student] = $this->fixture('approved');
        $guardianHeaders = ['X-Organization-ID' => $org->id, 'X-Organization-Role' => 'guardian'];
        $managerHeaders = ['X-Organization-ID' => $org->id, 'X-Organization-Role' => 'school_manager'];
        $teacher = $this->user('Teacher');
        OrganizationMembership::create(['id' => (string) Str::ulid(), 'organization_id' => $org->id, 'user_id' => $teacher->id, 'role_key' => 'teacher', 'permissions' => [], 'status' => 'active']);
        $uploaded = $this->actingAs($guardian)->withHeaders($guardianHeaders)->post('/api/family/registration/'.$family->id.'/documents', ['document_type' => 'insurance', 'student_id' => $student->id, 'file' => UploadedFile::fake()->create('insurance.pdf', 100, 'application/pdf')])->assertCreated()->json('document');
        $this->actingAs($manager)->withHeaders($managerHeaders)->getJson('/api/admin/family-documents?status=pending')->assertOk()->assertJsonPath('data.0.id', $uploaded['id'])->assertJsonPath('data.0.family.registration_status', 'approved')->assertJsonMissingPath('data.0.disk_path');
        $this->actingAs($teacher)->withHeaders(['X-Organization-ID' => $org->id, 'X-Organization-Role' => 'teacher'])->getJson('/api/admin/family-documents?status=pending')->assertForbidden();
    }

    public function test_unrelated_guardian_cannot_download_family_document(): void
    {
        Storage::fake('private');
        [$org,$guardian,$manager,$family,$student] = $this->fixture();
        $other = $this->user('Other guardian');
        $otherOrg = Organization::create(['id' => (string) Str::ulid(), 'name' => 'Other family tenant', 'slug' => 'other-family-'.Str::lower(Str::random(7)), 'type' => 'school', 'status' => 'active']);
        OrganizationMembership::create(['id' => (string) Str::ulid(), 'organization_id' => $otherOrg->id, 'user_id' => $manager->id, 'role_key' => 'school_manager', 'permissions' => [], 'status' => 'active']);
        OrganizationMembership::create(['id' => (string) Str::ulid(), 'organization_id' => $org->id, 'user_id' => $other->id, 'role_key' => 'teacher', 'permissions' => [], 'status' => 'active']);
        $upload = UploadedFile::fake()->create('proof.pdf', 100, 'application/pdf');
        $document = $this->actingAs($guardian)->withHeaders(['X-Organization-ID' => $org->id, 'X-Organization-Role' => 'guardian'])->post('/api/family/registration/'.$family->id.'/documents', ['document_type' => 'other', 'file' => $upload])->assertCreated()->json('document');
        $this->actingAs($other)->withHeaders(['X-Organization-ID' => $org->id, 'X-Organization-Role' => 'teacher'])->get('/api/family/registration/'.$family->id.'/documents/'.$document['id'].'/download')->assertNotFound();
        $otherTenantHeaders = ['X-Organization-ID' => $otherOrg->id, 'X-Organization-Role' => 'school_manager'];
        $this->actingAs($manager)->withHeaders($otherTenantHeaders)->get('/api/family/registration/'.$family->id.'/documents/'.$document['id'].'/download')->assertNotFound();
        $this->actingAs($manager)->withHeaders($otherTenantHeaders)->patchJson('/api/admin/family-documents/'.$document['id'], ['status' => 'accepted', 'note' => 'Must remain tenant-bound'])->assertNotFound();
        $this->actingAs($manager)->withHeaders($otherTenantHeaders)->getJson('/api/admin/family-documents?status=pending')->assertOk()->assertJsonCount(0, 'data');
        $this->assertDatabaseHas('family_documents', ['id' => $document['id'], 'organization_id' => $org->id, 'review_status' => 'pending']);
    }

    public function test_guardian_cannot_read_or_mutate_a_family_from_another_tenant(): void
    {
        [$org,$guardian,,$family,$student] = $this->fixture('approved');
        $otherOrg = Organization::create(['id' => (string) Str::ulid(), 'name' => 'Other guardian tenant', 'slug' => 'guardian-other-'.Str::lower(Str::random(7)), 'type' => 'school', 'status' => 'active']);
        OrganizationMembership::create(['id' => (string) Str::ulid(), 'organization_id' => $otherOrg->id, 'user_id' => $guardian->id, 'role_key' => 'guardian', 'permissions' => [], 'status' => 'active']);
        BotConnection::create(['id' => (string) Str::ulid(), 'organization_id' => $otherOrg->id, 'user_id' => $guardian->id, 'platform' => 'telegram', 'external_chat_id' => 'cross-tenant-chat-'.Str::random(8), 'status' => 'active', 'connected_at' => now()]);
        $headers = ['X-Organization-ID' => $otherOrg->id, 'X-Organization-Role' => 'guardian'];
        $this->actingAs($guardian)->withHeaders($headers)->getJson('/api/family/registration/'.$family->id.'/documents')->assertNotFound();
        $this->actingAs($guardian)->withHeaders($headers)->postJson('/api/family/registration/'.$family->id.'/changes', ['reason' => 'Cross tenant modification attempt should fail.', 'students' => [['id' => $student->id, 'first_name' => 'Changed', 'last_name' => 'Learner', 'birth_date' => '2015-01-01', 'grade' => 'grade-5', 'gender' => 'other']]])->assertNotFound();
        $this->assertDatabaseHas('families', ['id' => $family->id, 'organization_id' => $org->id, 'registration_status' => 'approved']);
        $this->assertDatabaseMissing('family_change_requests', ['family_id' => $family->id]);
    }

    public function test_parent_can_submit_approved_profile_correction_and_staff_must_approve_before_application(): void
    {
        [$org,$guardian,$manager,$family,$student] = $this->fixture();
        $guardianHeaders = ['X-Organization-ID' => $org->id, 'X-Organization-Role' => 'guardian'];
        $managerHeaders = ['X-Organization-ID' => $org->id, 'X-Organization-Role' => 'school_manager'];
        $payload = ['reason' => 'Correct the registered student name and grade.', 'students' => [['id' => $student->id, 'first_name' => 'Samuel', 'last_name' => 'Learner', 'birth_date' => '2015-01-01', 'grade' => 'grade-5', 'gender' => 'other']]];
        $request = $this->actingAs($guardian)->withHeaders($guardianHeaders)->postJson('/api/family/registration/'.$family->id.'/changes', $payload)->assertCreated()->json('request');
        $this->assertSame('Sam', $student->fresh()->first_name);
        $queue = $this->actingAs($manager)->withHeaders($managerHeaders)->getJson('/api/admin/family-change-requests?status=pending')->assertOk()->assertJsonPath('data.0.id', $request['id'])->json('data.0');
        $this->actingAs($manager)->withHeaders($managerHeaders)->patchJson('/api/admin/family-change-requests/'.$request['id'], ['status' => 'approved', 'review_note' => 'Verified against the school record'])->assertOk();
        $this->assertSame('Samuel', $student->fresh()->first_name);
        $this->assertSame('grade-5', $student->fresh()->grade);
        $this->actingAs($guardian)->withHeaders($guardianHeaders)->getJson('/api/family/registration/'.$family->id.'/changes')->assertOk()->assertJsonPath('data.0.status', 'approved');
    }

    public function test_family_appeal_returns_the_case_to_review_queue_only_when_accepted(): void
    {
        [$org,$guardian,$manager,$family] = $this->fixture('changes_requested');
        $guardianHeaders = ['X-Organization-ID' => $org->id, 'X-Organization-Role' => 'guardian'];
        $managerHeaders = ['X-Organization-ID' => $org->id, 'X-Organization-Role' => 'school_manager'];
        $appeal = $this->actingAs($guardian)->withHeaders($guardianHeaders)->postJson('/api/family/registration/'.$family->id.'/appeals', ['reason' => 'The requested item was already submitted; please re-check the attached document.'])->assertCreated()->json('appeal');
        $this->actingAs($manager)->withHeaders($managerHeaders)->getJson('/api/admin/family-appeals?status=active')->assertOk()->assertJsonPath('data.0.id', $appeal['id']);
        $this->actingAs($manager)->withHeaders($managerHeaders)->patchJson('/api/admin/family-appeals/'.$appeal['id'], ['status' => 'in_review'])->assertOk()->assertJsonPath('appeal.status', 'in_review');
        $this->assertDatabaseHas('family_appeals', ['id' => $appeal['id'], 'status' => 'in_review']);
        $this->actingAs($manager)->withHeaders($managerHeaders)->patchJson('/api/admin/family-appeals/'.$appeal['id'], ['status' => 'accepted', 'resolution_note' => 'Appeal accepted; documents will be re-reviewed.'])->assertOk();
        $this->assertDatabaseHas('families', ['id' => $family->id, 'registration_status' => 'pending']);
        $this->assertDatabaseHas('family_appeals', ['id' => $appeal['id'], 'status' => 'accepted']);
        $this->actingAs($guardian)->withHeaders($guardianHeaders)->getJson('/api/family/registration')->assertOk()->assertJsonPath('data.0.status', 'pending');
    }
}
