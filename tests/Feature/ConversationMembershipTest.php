<?php

namespace Tests\Feature;

use App\Models\Attachment;
use App\Models\Conversation;
use App\Models\Message;
use App\Models\MessageReport;
use App\Models\Organization;
use App\Models\OrganizationMembership;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

class ConversationMembershipTest extends TestCase
{
    use RefreshDatabase;

    private function user(string $name): User
    {
        return User::create(['id' => (string) Str::ulid(), 'name' => $name, 'password' => 'long-test-password', 'status' => 'active', 'password_change_required' => false]);
    }

    private function member(Organization $org, User $user, string $role, array $permissions = []): void
    {
        OrganizationMembership::create(['id' => (string) Str::ulid(), 'organization_id' => $org->id, 'user_id' => $user->id, 'role_key' => $role, 'permissions' => $permissions, 'status' => 'active']);
    }

    public function test_conversation_owner_can_add_and_remove_members_but_cannot_remove_the_owner(): void
    {
        $org = Organization::create(['id' => (string) Str::ulid(), 'name' => 'Chat school', 'slug' => 'chat-'.Str::lower(Str::random(8)), 'type' => 'school', 'status' => 'active']);
        $owner = $this->user('Owner');
        $participant = $this->user('Participant');
        $newMember = $this->user('New member');
        $moderator = $this->user('Moderator');
        $this->member($org, $owner, 'teacher', ['comms.create' => true]);
        $this->member($org, $participant, 'teacher');
        $this->member($org, $newMember, 'staff');
        $this->member($org, $moderator, 'staff', ['comms.moderate' => true]);
        $headers = ['X-Organization-ID' => $org->id, 'X-Organization-Role' => 'teacher'];
        $staffHeaders = ['X-Organization-ID' => $org->id, 'X-Organization-Role' => 'staff'];
        $created = $this->actingAs($owner)->withHeaders($headers)->postJson('/api/conversations', ['title' => 'Project group', 'type' => 'group', 'participant_ids' => [$participant->id]])->assertCreated();
        $conversationId = $created->json('conversation.id');
        $this->assertDatabaseHas('conversation_members', ['conversation_id' => $conversationId, 'user_id' => $owner->id]);
        $message = Message::create(['id' => (string) Str::ulid(), 'conversation_id' => $conversationId, 'sender_id' => $owner->id, 'body' => 'Needle-sensitive discussion', 'attachments' => [], 'status' => 'sent']);
        $this->actingAs($participant)->withHeaders($headers)->getJson('/api/conversations/'.$conversationId.'/messages?q=Needle-sensitive')->assertOk()->assertJsonCount(1, 'data');
        $this->actingAs($newMember)->withHeaders($staffHeaders)->getJson('/api/conversations/'.$conversationId.'/messages?q=Needle-sensitive')->assertForbidden();
        $this->actingAs($participant)->withHeaders($headers)->postJson('/api/messages/'.$message->id.'/report', ['reason' => 'This message is inappropriate'])->assertCreated();
        $this->actingAs($participant)->withHeaders($headers)->postJson('/api/messages/'.$message->id.'/report', ['reason' => 'This message is inappropriate'])->assertStatus(409);
        $this->actingAs($newMember)->withHeaders($staffHeaders)->getJson('/api/admin/message-reports')->assertForbidden();
        $report = $this->actingAs($moderator)->withHeaders($staffHeaders)->getJson('/api/admin/message-reports?status=open')->assertOk()->assertJsonCount(1, 'data')->json('data.0');
        $this->actingAs($moderator)->withHeaders($staffHeaders)->patchJson('/api/admin/message-reports/'.$report['id'], ['status' => 'resolved', 'resolution_note' => 'Reviewed; no further action.'])->assertOk()->assertJsonPath('report.status', 'resolved');
        $this->actingAs($participant)->withHeaders($headers)->postJson('/api/conversations/'.$conversationId.'/members', ['participant_ids' => [$newMember->id]])->assertForbidden();
        $this->actingAs($owner)->withHeaders($headers)->postJson('/api/conversations/'.$conversationId.'/members', ['participant_ids' => [$newMember->id]])->assertOk()->assertJsonPath('added_count', 1);
        $this->assertDatabaseHas('conversation_members', ['conversation_id' => $conversationId, 'user_id' => $newMember->id]);
        $this->actingAs($owner)->withHeaders($headers)->deleteJson('/api/conversations/'.$conversationId.'/members/'.$owner->id)->assertStatus(409);
        $this->actingAs($owner)->withHeaders($headers)->deleteJson('/api/conversations/'.$conversationId.'/members/'.$newMember->id)->assertOk();
        $this->assertDatabaseMissing('conversation_members', ['conversation_id' => $conversationId, 'user_id' => $newMember->id]);
        $this->assertDatabaseHas('conversations', ['id' => $conversationId, 'created_by' => $owner->id]);
    }

    public function test_message_report_queue_and_review_ignore_reports_linked_to_foreign_conversations(): void
    {
        $selected = Organization::create(['id' => (string) Str::ulid(), 'name' => 'Report tenant', 'slug' => 'report-tenant-'.Str::lower(Str::random(7)), 'type' => 'school', 'status' => 'active']);
        $foreign = Organization::create(['id' => (string) Str::ulid(), 'name' => 'Foreign report tenant', 'slug' => 'foreign-report-'.Str::lower(Str::random(7)), 'type' => 'school', 'status' => 'active']);
        $moderator = $this->user('Report moderator');
        $reporter = $this->user('Report author');
        $this->member($selected, $moderator, 'staff', ['comms.moderate' => true]);
        $foreignConversation = Conversation::create(['id' => (string) Str::ulid(), 'organization_id' => $foreign->id, 'type' => 'direct', 'title' => 'Foreign private conversation', 'created_by' => $reporter->id, 'is_locked' => false]);
        $foreignMessage = Message::create(['id' => (string) Str::ulid(), 'conversation_id' => $foreignConversation->id, 'sender_id' => $reporter->id, 'body' => 'Foreign confidential message', 'attachments' => [], 'status' => 'sent']);
        $report = MessageReport::create(['id' => (string) Str::ulid(), 'organization_id' => $selected->id, 'conversation_id' => $foreignConversation->id, 'message_id' => $foreignMessage->id, 'reporter_id' => $reporter->id, 'reason' => 'Mislinked report', 'status' => 'open']);
        $headers = ['X-Organization-ID' => $selected->id, 'X-Organization-Role' => 'staff'];
        $this->actingAs($moderator)->withHeaders($headers)->getJson('/api/admin/message-reports')->assertOk()->assertJsonPath('total', 0)->assertJsonMissing(['body' => 'Foreign confidential message'])->assertJsonMissing(['title' => 'Foreign private conversation']);
        $this->actingAs($moderator)->withHeaders($headers)->patchJson('/api/admin/message-reports/'.$report->id, ['status' => 'resolved', 'resolution_note' => 'Should remain untouched'])->assertNotFound();
        $this->assertDatabaseHas('message_reports', ['id' => $report->id, 'status' => 'open', 'resolution_note' => null]);
    }

    public function test_deleting_message_does_not_detach_a_foreign_tenant_attachment_with_a_mislinked_conversation_id(): void
    {
        $selected = Organization::create(['id' => (string) Str::ulid(), 'name' => 'Message attachment tenant', 'slug' => 'message-attach-'.Str::lower(Str::random(7)), 'type' => 'school', 'status' => 'active']);
        $foreign = Organization::create(['id' => (string) Str::ulid(), 'name' => 'Foreign attachment tenant', 'slug' => 'foreign-attach-'.Str::lower(Str::random(7)), 'type' => 'school', 'status' => 'active']);
        $owner = $this->user('Attachment message owner');
        $this->member($selected, $owner, 'teacher');
        $conversation = Conversation::create(['id' => (string) Str::ulid(), 'organization_id' => $selected->id, 'type' => 'group', 'title' => 'Selected conversation', 'created_by' => $owner->id, 'is_locked' => false]);
        $conversation->members()->attach($owner->id, ['member_role' => 'owner']);
        $file = Attachment::create(['id' => (string) Str::ulid(), 'organization_id' => $foreign->id, 'uploader_id' => $owner->id, 'conversation_id' => $conversation->id, 'disk_path' => 'foreign/private.pdf', 'original_name' => 'foreign.pdf', 'mime_type' => 'application/pdf', 'size_bytes' => 100]);
        $message = Message::create(['id' => (string) Str::ulid(), 'conversation_id' => $conversation->id, 'sender_id' => $owner->id, 'body' => 'Message with malformed foreign attachment link', 'attachments' => [$file->id], 'status' => 'sent']);
        $headers = ['X-Organization-ID' => $selected->id, 'X-Organization-Role' => 'teacher'];
        $this->actingAs($owner)->withHeaders($headers)->deleteJson('/api/messages/'.$message->id)->assertOk()->assertJsonPath('status', 'deleted');
        $this->assertDatabaseHas('attachments', ['id' => $file->id, 'organization_id' => $foreign->id, 'conversation_id' => $conversation->id]);
        $this->assertDatabaseHas('messages', ['id' => $message->id, 'attachments' => '[]', 'status' => 'deleted']);
    }

    public function test_comms_manage_allows_an_existing_member_to_manage_only_that_conversation(): void
    {
        $org = Organization::create(['id' => (string) Str::ulid(), 'name' => 'Delegated conversation school', 'slug' => 'delegated-chat-'.Str::lower(Str::random(8)), 'type' => 'school', 'status' => 'active']);
        $owner = $this->user('Conversation owner');
        $manager = $this->user('Conversation manager');
        $ordinary = $this->user('Ordinary member');
        $newMember = $this->user('New participant');
        $this->member($org, $owner, 'teacher', ['comms.create' => true]);
        $this->member($org, $manager, 'staff', ['comms.manage' => true]);
        $this->member($org, $ordinary, 'staff');
        $this->member($org, $newMember, 'staff');
        $teacherHeaders = ['X-Organization-ID' => $org->id, 'X-Organization-Role' => 'teacher'];
        $staffHeaders = ['X-Organization-ID' => $org->id, 'X-Organization-Role' => 'staff'];
        $created = $this->actingAs($owner)->withHeaders($teacherHeaders)->postJson('/api/conversations', ['title' => 'Delegated group', 'type' => 'group', 'participant_ids' => [$manager->id, $ordinary->id]])->assertCreated();
        $conversationId = $created->json('conversation.id');
        $this->actingAs($ordinary)->withHeaders($staffHeaders)->postJson('/api/conversations/'.$conversationId.'/members', ['participant_ids' => [$newMember->id]])->assertForbidden();
        $this->actingAs($manager)->withHeaders($staffHeaders)->postJson('/api/conversations/'.$conversationId.'/members', ['participant_ids' => [$newMember->id]])->assertOk()->assertJsonPath('added_count', 1);
        $this->assertDatabaseHas('conversation_members', ['conversation_id' => $conversationId, 'user_id' => $newMember->id]);
    }

    public function test_owner_can_transfer_ownership_and_members_can_leave_without_leaving_an_orphan_owner(): void
    {
        $org = Organization::create(['id' => (string) Str::ulid(), 'name' => 'Ownership school', 'slug' => 'ownership-'.Str::lower(Str::random(8)), 'type' => 'school', 'status' => 'active']);
        $owner = $this->user('Original owner');
        $participant = $this->user('New owner');
        $this->member($org, $owner, 'teacher', ['comms.create' => true]);
        $this->member($org, $participant, 'teacher');
        $headers = ['X-Organization-ID' => $org->id, 'X-Organization-Role' => 'teacher'];
        $created = $this->actingAs($owner)->withHeaders($headers)->postJson('/api/conversations', ['title' => 'Ownership group', 'type' => 'group', 'participant_ids' => [$participant->id]])->assertCreated();
        $id = $created->json('conversation.id');
        $this->actingAs($owner)->withHeaders($headers)->patchJson('/api/conversations/'.$id.'/owner', ['user_id' => $participant->id])->assertOk()->assertJsonPath('conversation.created_by', $participant->id);
        $this->assertDatabaseHas('conversation_members', ['conversation_id' => $id, 'user_id' => $participant->id, 'member_role' => 'owner']);
        $this->assertDatabaseHas('conversation_members', ['conversation_id' => $id, 'user_id' => $owner->id, 'member_role' => 'member']);
        $this->actingAs($owner)->withHeaders($headers)->postJson('/api/conversations/'.$id.'/leave')->assertOk()->assertJsonPath('status', 'left');
        $this->assertDatabaseMissing('conversation_members', ['conversation_id' => $id, 'user_id' => $owner->id]);
        $this->actingAs($participant)->withHeaders($headers)->postJson('/api/conversations/'.$id.'/leave')->assertStatus(409);
    }

    public function test_group_recipient_picker_only_lists_active_accounts_in_the_selected_tenant_and_hides_self(): void
    {
        $org = Organization::create(['id' => (string) Str::ulid(), 'name' => 'Picker school', 'slug' => 'picker-'.Str::lower(Str::random(8)), 'type' => 'school', 'status' => 'active']);
        $otherOrg = Organization::create(['id' => (string) Str::ulid(), 'name' => 'Other school', 'slug' => 'picker-other-'.Str::lower(Str::random(8)), 'type' => 'school', 'status' => 'active']);
        $owner = $this->user('Owner');
        $inside = $this->user('Inside tenant');
        $outside = $this->user('Outside tenant');
        $this->member($org, $owner, 'teacher', ['comms.create' => true]);
        $this->member($org, $inside, 'staff');
        $this->member($otherOrg, $outside, 'teacher');
        $headers = ['X-Organization-ID' => $org->id, 'X-Organization-Role' => 'teacher'];
        $this->actingAs($owner)->withHeaders($headers)->getJson('/api/conversation-members/eligible?q=tenant')->assertOk()->assertJsonPath('total', 1)->assertJsonFragment(['id' => $inside->id, 'name' => 'Inside tenant'])->assertJsonMissing(['id' => $owner->id])->assertJsonMissing(['id' => $outside->id]);
        $this->actingAs($inside)->withHeaders($headers)->getJson('/api/conversation-members/eligible')->assertForbidden();
    }

    public function test_future_and_expired_memberships_are_not_eligible_conversation_participants(): void
    {
        $org = Organization::create(['id' => (string) Str::ulid(), 'name' => 'Dated membership school', 'slug' => 'dated-'.Str::lower(Str::random(8)), 'type' => 'school', 'status' => 'active']);
        $owner = $this->user('Conversation owner');
        $future = $this->user('Future participant');
        $expired = $this->user('Expired participant');
        $this->member($org, $owner, 'teacher', ['comms.create' => true]);
        OrganizationMembership::create(['id' => (string) Str::ulid(), 'organization_id' => $org->id, 'user_id' => $future->id, 'role_key' => 'staff', 'permissions' => [], 'status' => 'active', 'starts_at' => now()->addDay()]);
        OrganizationMembership::create(['id' => (string) Str::ulid(), 'organization_id' => $org->id, 'user_id' => $expired->id, 'role_key' => 'staff', 'permissions' => [], 'status' => 'active', 'ends_at' => now()->subSecond()]);
        $headers = ['X-Organization-ID' => $org->id, 'X-Organization-Role' => 'teacher'];

        $this->actingAs($owner)->withHeaders($headers)->getJson('/api/conversation-members/eligible')
            ->assertOk()->assertJsonPath('total', 0)->assertJsonMissing(['id' => $future->id])->assertJsonMissing(['id' => $expired->id]);
        $this->actingAs($owner)->withHeaders($headers)->postJson('/api/conversations', ['type' => 'group', 'participant_ids' => [$future->id]])->assertUnprocessable();
        $this->actingAs($owner)->withHeaders($headers)->postJson('/api/conversations', ['type' => 'group', 'participant_ids' => [$expired->id]])->assertUnprocessable();
    }
}
