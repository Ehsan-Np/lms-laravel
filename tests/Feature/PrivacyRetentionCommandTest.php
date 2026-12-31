<?php

namespace Tests\Feature;

use App\Models\Conversation;
use App\Models\Family;
use App\Models\FamilyDocument;
use App\Models\Message;
use App\Models\MessageReport;
use App\Models\Organization;
use App\Models\OrganizationRetentionPolicy;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;

class PrivacyRetentionCommandTest extends TestCase
{
    use RefreshDatabase;

    private function organization(): Organization
    {
        return Organization::create(['id' => (string) Str::ulid(), 'name' => 'Retention test', 'slug' => 'retention-'.Str::lower(Str::random(8)), 'type' => 'school', 'status' => 'active']);
    }

    private function user(string $name): User
    {
        return User::create(['id' => (string) Str::ulid(), 'name' => $name, 'password' => 'long-test-password', 'status' => 'active', 'password_change_required' => false]);
    }

    public function test_retention_is_disabled_by_default_and_execute_requires_explicit_confirmation(): void
    {
        config(['privacy.retention.family_documents_days' => null, 'privacy.retention.deleted_messages_days' => null]);
        $this->artisan('privacy:retention')->expectsOutputToContain('Dry run only')->assertExitCode(0);
        $this->artisan('privacy:retention', ['--execute' => true])->expectsOutputToContain('Permanent deletion is gated')->assertExitCode(1);
    }

    public function test_opt_in_retention_only_purges_soft_deleted_unheld_docs_and_unreported_messages(): void
    {
        Storage::fake('private');
        config(['privacy.retention.family_documents_days' => 30, 'privacy.retention.deleted_messages_days' => 30]);
        $org = $this->organization();
        $owner = $this->user('Owner');
        $reporter = $this->user('Reporter');
        OrganizationRetentionPolicy::create([
            'id' => (string) Str::ulid(), 'organization_id' => $org->id,
            'family_documents_days' => 30, 'deleted_messages_days' => 30,
            'approved_for_permanent_deletion' => true, 'updated_by' => $owner->id, 'approved_at' => now(),
        ]);
        $family = Family::create(['id' => (string) Str::ulid(), 'organization_id' => $org->id, 'created_by' => $owner->id, 'title' => 'Retention family', 'registration_status' => 'approved']);
        $oldPath = 'family-documents/'.$org->id.'/expired.pdf';
        Storage::disk('private')->put($oldPath, 'encrypted-test-content');
        $expired = FamilyDocument::create(['id' => (string) Str::ulid(), 'organization_id' => $org->id, 'family_id' => $family->id, 'uploaded_by' => $owner->id, 'document_type' => 'identity', 'disk_path' => $oldPath, 'original_name' => 'expired.pdf', 'mime_type' => 'application/pdf', 'size_bytes' => 24, 'review_status' => 'accepted']);
        $expired->delete();
        DB::table('family_documents')->where('id', $expired->id)->update(['deleted_at' => now()->subDays(45), 'retention_hold_until' => null]);
        $heldPath = 'family-documents/'.$org->id.'/held.pdf';
        Storage::disk('private')->put($heldPath, 'held');
        $held = FamilyDocument::create(['id' => (string) Str::ulid(), 'organization_id' => $org->id, 'family_id' => $family->id, 'uploaded_by' => $owner->id, 'document_type' => 'identity', 'disk_path' => $heldPath, 'original_name' => 'held.pdf', 'mime_type' => 'application/pdf', 'size_bytes' => 4, 'review_status' => 'accepted']);
        $held->delete();
        DB::table('family_documents')->where('id', $held->id)->update(['deleted_at' => now()->subDays(45), 'retention_hold_until' => now()->addYear()]);

        $conversation = Conversation::create(['id' => (string) Str::ulid(), 'organization_id' => $org->id, 'type' => 'direct', 'title' => 'Retention test', 'created_by' => $owner->id, 'is_locked' => false]);
        $oldMessage = Message::create(['id' => (string) Str::ulid(), 'conversation_id' => $conversation->id, 'sender_id' => $owner->id, 'body' => 'Already deleted old message', 'attachments' => [], 'status' => 'deleted', 'deleted_at' => now()->subDays(45)]);
        $reportedMessage = Message::create(['id' => (string) Str::ulid(), 'conversation_id' => $conversation->id, 'sender_id' => $owner->id, 'body' => 'Reported message remains', 'attachments' => [], 'status' => 'deleted', 'deleted_at' => now()->subDays(45)]);
        MessageReport::create(['id' => (string) Str::ulid(), 'organization_id' => $org->id, 'conversation_id' => $conversation->id, 'message_id' => $reportedMessage->id, 'reporter_id' => $reporter->id, 'reason' => 'Evidence retention test', 'status' => 'resolved', 'reviewed_by' => $owner->id, 'reviewed_at' => now()->subDays(40), 'resolution_note' => 'Keep moderation evidence']);

        $this->artisan('privacy:retention')->expectsOutputToContain('Dry run only')->assertExitCode(0);
        $this->assertSoftDeleted('family_documents', ['id' => $expired->id]);
        $this->assertDatabaseHas('messages', ['id' => $oldMessage->id]);

        $this->artisan('privacy:retention', ['--execute' => true, '--confirm' => 'PRIVACY-RETENTION-EXECUTION'])->assertExitCode(0);
        $this->assertDatabaseMissing('family_documents', ['id' => $expired->id]);
        $this->assertSoftDeleted('family_documents', ['id' => $held->id]);
        Storage::disk('private')->assertMissing($oldPath);
        Storage::disk('private')->assertExists($heldPath);
        $this->assertDatabaseMissing('messages', ['id' => $oldMessage->id]);
        $this->assertDatabaseHas('messages', ['id' => $reportedMessage->id, 'body' => 'Reported message remains']);
        $this->assertDatabaseHas('message_reports', ['message_id' => $reportedMessage->id, 'resolution_note' => 'Keep moderation evidence']);
        $this->assertDatabaseHas('audit_events', ['event_key' => 'privacy.retention.executed']);
    }
}
