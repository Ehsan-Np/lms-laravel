<?php

namespace Tests\Feature;

use App\Models\Attachment;
use App\Models\Conversation;
use App\Models\Message;
use App\Models\Organization;
use App\Models\OrganizationMembership;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;

class ConversationAttachmentLifecycleTest extends TestCase
{
    use RefreshDatabase;

    private function user(string $name): User
    {
        return User::create(['id' => (string) Str::ulid(), 'name' => $name, 'password' => 'long-test-password', 'status' => 'active', 'password_change_required' => false]);
    }

    private function org(): Organization
    {
        return Organization::create(['id' => (string) Str::ulid(), 'name' => 'Attachment school', 'slug' => 'attach-'.Str::lower(Str::random(8)), 'type' => 'school', 'status' => 'active']);
    }

    private function member(Organization $org, User $user, string $role): void
    {
        OrganizationMembership::create(['id' => (string) Str::ulid(), 'organization_id' => $org->id, 'user_id' => $user->id, 'role_key' => $role, 'permissions' => [], 'status' => 'active']);
    }

    public function test_uploader_can_queue_private_unattached_file_for_deletion_but_cannot_delete_sent_attachment(): void
    {
        Storage::fake('private');
        $org = $this->org();
        $owner = $this->user('Owner');
        $other = $this->user('Other');
        $this->member($org, $owner, 'teacher');
        $this->member($org, $other, 'teacher');
        $headers = ['X-Organization-ID' => $org->id, 'X-Organization-Role' => 'teacher'];
        $uploaded = $this->actingAs($owner)->withHeaders($headers)->post('/api/attachments', ['file' => UploadedFile::fake()->create('draft.pdf', 20, 'application/pdf')])->assertCreated()->json();
        $draft = Attachment::findOrFail($uploaded['id']);
        Storage::disk('private')->assertExists($draft->disk_path);
        OrganizationMembership::where('organization_id', $org->id)->where('user_id', $other->id)->firstOrFail()->update(['permissions' => ['attachments.manage' => true]]);
        $this->actingAs($other)->withHeaders($headers)->get('/api/attachments/'.$draft->id)->assertOk();
        $this->actingAs($other)->withHeaders($headers)->deleteJson('/api/attachments/'.$draft->id)->assertNotFound();
        $this->actingAs($owner)->withHeaders($headers)->deleteJson('/api/attachments/'.$draft->id)->assertOk()->assertJsonPath('status', 'deletion_queued');
        $this->assertDatabaseMissing('attachments', ['id' => $draft->id]);
        $this->assertDatabaseHas('attachment_prune_queue', ['attachment_id' => $draft->id, 'disk_path' => $draft->disk_path]);
        Storage::disk('private')->assertExists($draft->disk_path);
        $sent = $this->actingAs($owner)->withHeaders($headers)->post('/api/attachments', ['file' => UploadedFile::fake()->create('sent.pdf', 20, 'application/pdf')])->assertCreated()->json();
        $conversation = Conversation::create(['id' => (string) Str::ulid(), 'organization_id' => $org->id, 'type' => 'direct', 'created_by' => $owner->id]);
        $conversation->members()->attach($owner->id, ['member_role' => 'owner']);
        $message = Message::create(['id' => (string) Str::ulid(), 'conversation_id' => $conversation->id, 'sender_id' => $owner->id, 'body' => 'Sent', 'attachments' => [$sent['id']], 'status' => 'sent']);
        Attachment::whereKey($sent['id'])->update(['conversation_id' => $conversation->id]);
        $this->actingAs($owner)->withHeaders($headers)->getJson('/api/conversations/'.$conversation->id.'/messages')->assertOk()->assertJsonPath('data.0.attachment_files.0.name', 'sent.pdf');
        $this->actingAs($other)->withHeaders($headers)->get('/api/attachments/'.$sent['id'])->assertForbidden();
        $this->actingAs($owner)->withHeaders($headers)->get('/api/attachments/'.$sent['id'])->assertOk();
        $this->actingAs($owner)->withHeaders($headers)->deleteJson('/api/attachments/'.$sent['id'])->assertStatus(409);
        $this->assertDatabaseHas('attachments', ['id' => $sent['id'], 'conversation_id' => $conversation->id]);
        $this->assertDatabaseHas('messages', ['id' => $message->id]);
        $this->actingAs($other)->withHeaders($headers)->deleteJson('/api/messages/'.$message->id.'/attachments/'.$sent['id'])->assertForbidden();
        $this->actingAs($owner)->withHeaders($headers)->deleteJson('/api/messages/'.$message->id.'/attachments/'.$sent['id'])->assertOk()->assertJsonPath('status', 'deleted');
        $this->assertDatabaseMissing('attachments', ['id' => $sent['id']]);
        $this->assertDatabaseHas('attachment_prune_queue', ['attachment_id' => $sent['id']]);
        $this->assertDatabaseHas('messages', ['id' => $message->id, 'attachments' => '[]']);
    }
}
