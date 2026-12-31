<?php

namespace Tests\Feature;

use App\Models\Attachment;
use App\Models\Classroom;
use App\Models\Conversation;
use App\Models\Message;
use App\Models\MessageReport;
use App\Models\Organization;
use App\Models\OrganizationMembership;
use App\Models\Student;
use App\Models\StudentEnrollment;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;

class StudentMessagingPrivacyTest extends TestCase
{
    use RefreshDatabase;

    private function organization(string $name): Organization
    {
        return Organization::create(['id' => (string) Str::ulid(), 'name' => $name, 'slug' => Str::slug($name).'-'.Str::lower(Str::random(8)), 'type' => 'school', 'status' => 'active']);
    }

    private function user(string $name, bool $platformAdmin = false): User
    {
        return User::create(['id' => (string) Str::ulid(), 'name' => $name, 'password' => 'long-test-password', 'status' => 'active', 'is_platform_admin' => $platformAdmin, 'password_change_required' => false]);
    }

    private function membership(Organization $organization, User $user, string $role, array $permissions = []): void
    {
        OrganizationMembership::create(['id' => (string) Str::ulid(), 'organization_id' => $organization->id, 'user_id' => $user->id, 'role_key' => $role, 'permissions' => $permissions, 'status' => 'active']);
    }

    private function student(Organization $organization, User $user): Student
    {
        return Student::create(['id' => (string) Str::ulid(), 'organization_id' => $organization->id, 'user_id' => $user->id, 'student_number' => 'STU-'.Str::upper(Str::random(8)), 'first_name' => $user->name, 'last_name' => 'Student', 'registration_status' => 'active']);
    }

    public function test_student_can_start_private_group_with_peers_teachers_and_school_managers_only(): void
    {
        $organization = $this->organization('Student messaging school');
        $otherOrganization = $this->organization('Different school');
        $studentUser = $this->user('Student A');
        $peer = $this->user('Student B');
        $teacher = $this->user('Teacher');
        $manager = $this->user('School manager');
        $staff = $this->user('Non-teaching staff');
        $outsideTeacher = $this->user('Outside teacher');
        $this->membership($organization, $studentUser, 'student');
        $this->membership($organization, $peer, 'student');
        $this->membership($organization, $teacher, 'teacher');
        $this->membership($organization, $manager, 'school_manager');
        $this->membership($organization, $staff, 'staff');
        $this->membership($otherOrganization, $outsideTeacher, 'teacher');
        $studentRecord = $this->student($organization, $studentUser);
        $peerRecord = $this->student($organization, $peer);
        $classroom = Classroom::create(['id' => (string) Str::ulid(), 'organization_id' => $organization->id, 'academic_year' => '1405-1406', 'grade' => 'دهم', 'field_of_study' => 'تجربی', 'section_name' => 'الف', 'status' => 'active']);
        $classroom->teachers()->attach($teacher->id);
        foreach ([$studentRecord, $peerRecord] as $record) {
            StudentEnrollment::create(['id' => (string) Str::ulid(), 'organization_id' => $organization->id, 'student_id' => $record->id, 'classroom_id' => $classroom->id, 'academic_year' => $classroom->academic_year, 'grade' => $classroom->grade, 'class_name' => $classroom->section_name, 'status' => 'active', 'starts_on' => today()]);
        }
        $headers = ['X-Organization-ID' => $organization->id, 'X-Organization-Role' => 'student'];

        $this->actingAs($studentUser)->withHeaders($headers)->getJson('/api/conversation-members/eligible')
            ->assertOk()->assertJsonFragment(['id' => $peer->id])->assertJsonFragment(['id' => $teacher->id])->assertJsonFragment(['id' => $manager->id])
            ->assertJsonMissing(['id' => $staff->id])->assertJsonMissing(['id' => $outsideTeacher->id]);
        $created = $this->actingAs($studentUser)->withHeaders($headers)->postJson('/api/conversations', ['type' => 'group', 'title' => 'Student support group', 'participant_ids' => [$peer->id, $teacher->id, $manager->id]])
            ->assertCreated()->assertJsonPath('conversation.type', 'group');
        $conversationId = $created->json('conversation.id');
        $this->assertNotEmpty($conversationId);
        $this->assertDatabaseHas('conversation_members', ['conversation_id' => $conversationId, 'user_id' => $studentUser->id]);
        $this->assertDatabaseHas('conversation_members', ['conversation_id' => $conversationId, 'user_id' => $peer->id]);
        $this->assertDatabaseHas('conversation_members', ['conversation_id' => $conversationId, 'user_id' => $teacher->id]);
        $this->assertDatabaseHas('conversation_members', ['conversation_id' => $conversationId, 'user_id' => $manager->id]);
        $this->actingAs($studentUser)->withHeaders($headers)->postJson('/api/conversations/'.$conversationId.'/messages', ['body' => 'Hello classmates and teacher'])->assertCreated();
        foreach ([[$peer, 'student'], [$teacher, 'teacher'], [$manager, 'school_manager']] as [$recipient,$role]) {
            $this->actingAs($recipient)->withHeaders(['X-Organization-ID' => $organization->id, 'X-Organization-Role' => $role])->getJson('/api/conversations/'.$conversationId.'/messages')->assertOk()->assertJsonFragment(['body' => 'Hello classmates and teacher']);
        }
        $this->actingAs($studentUser)->withHeaders($headers)->postJson('/api/conversations', ['type' => 'direct', 'participant_ids' => [$staff->id]])->assertUnprocessable();
    }

    public function test_student_peer_picker_ignores_enrollment_rows_from_a_foreign_tenant(): void
    {
        $org = $this->organization('Peer picker tenant');
        $foreign = $this->organization('Foreign enrollment tenant');
        $owner = $this->user('Local student owner');
        $peer = $this->user('Mislinked peer');
        $this->membership($org, $owner, 'student');
        $this->membership($org, $peer, 'student');
        $ownerRecord = $this->student($org, $owner);
        $peerRecord = $this->student($org, $peer);
        $classroom = Classroom::create(['id' => (string) Str::ulid(), 'organization_id' => $org->id, 'academic_year' => '1405-1406', 'grade' => 'grade-8', 'field_of_study' => 'science', 'section_name' => 'A', 'status' => 'active']);
        StudentEnrollment::create(['id' => (string) Str::ulid(), 'organization_id' => $org->id, 'student_id' => $ownerRecord->id, 'classroom_id' => $classroom->id, 'academic_year' => '1405-1406', 'grade' => 'grade-8', 'class_name' => 'A', 'status' => 'active', 'starts_on' => today()]);
        StudentEnrollment::create(['id' => (string) Str::ulid(), 'organization_id' => $foreign->id, 'student_id' => $peerRecord->id, 'classroom_id' => $classroom->id, 'academic_year' => '1405-1406', 'grade' => 'grade-8', 'class_name' => 'A', 'status' => 'active', 'starts_on' => today()]);
        $headers = ['X-Organization-ID' => $org->id, 'X-Organization-Role' => 'student'];
        $this->actingAs($owner)->withHeaders($headers)->getJson('/api/conversation-members/eligible')->assertOk()->assertJsonMissing(['id' => $peer->id])->assertJsonPath('total', 0);
        $this->actingAs($owner)->withHeaders($headers)->postJson('/api/conversations', ['type' => 'direct', 'participant_ids' => [$peer->id]])->assertUnprocessable();
    }

    public function test_school_manager_sees_only_conversations_they_joined_but_platform_admin_can_review_all_in_selected_tenant(): void
    {
        $organization = $this->organization('Conversation privacy tenant');
        $manager = $this->user('School manager');
        $member = $this->user('Conversation member');
        $platformAdmin = $this->user('Platform admin', true);
        $this->membership($organization, $manager, 'school_manager');
        $this->membership($organization, $member, 'teacher');
        $conversation = Conversation::create(['id' => (string) Str::ulid(), 'organization_id' => $organization->id, 'type' => 'direct', 'title' => 'Private student discussion', 'created_by' => $member->id]);
        $conversation->members()->attach($member->id, ['member_role' => 'owner']);
        Message::create(['id' => (string) Str::ulid(), 'conversation_id' => $conversation->id, 'sender_id' => $member->id, 'body' => 'Confidential message content', 'attachments' => [], 'status' => 'sent']);
        $foreignOrganization = $this->organization('Foreign conversation report tenant');
        $foreignConversation = Conversation::create(['id' => (string) Str::ulid(), 'organization_id' => $foreignOrganization->id, 'type' => 'direct', 'title' => 'Foreign confidential conversation', 'created_by' => $member->id]);
        $foreignMessage = Message::create(['id' => (string) Str::ulid(), 'conversation_id' => $foreignConversation->id, 'sender_id' => $member->id, 'body' => 'Foreign private report message', 'attachments' => [], 'status' => 'sent']);
        MessageReport::create(['id' => (string) Str::ulid(), 'organization_id' => $organization->id, 'conversation_id' => $foreignConversation->id, 'message_id' => $foreignMessage->id, 'reporter_id' => $member->id, 'reason' => 'Mislinked foreign report', 'status' => 'open']);
        Storage::fake('private');
        $attachmentPath = 'attachments/'.$organization->id.'/confidential.pdf';
        Storage::disk('private')->put($attachmentPath, 'secret attachment');
        $attachment = Attachment::create(['id' => (string) Str::ulid(), 'organization_id' => $organization->id, 'uploader_id' => $member->id, 'conversation_id' => $conversation->id, 'disk_path' => $attachmentPath, 'original_name' => 'confidential.pdf', 'mime_type' => 'application/pdf', 'size_bytes' => 18]);
        $headers = ['X-Organization-ID' => $organization->id, 'X-Organization-Role' => 'school_manager'];

        $this->actingAs($manager)->withHeaders($headers)->getJson('/api/conversations')->assertOk()->assertJsonCount(0, 'data');
        $this->actingAs($manager)->withHeaders($headers)->getJson('/api/conversations/'.$conversation->id.'/messages')->assertForbidden();
        $this->actingAs($manager)->withHeaders($headers)->get('/api/attachments/'.$attachment->id)->assertForbidden();
        $this->actingAs($manager)->withHeaders($headers)->postJson('/api/conversations/'.$conversation->id.'/members', ['participant_ids' => [$manager->id]])->assertForbidden();
        $this->actingAs($manager)->withHeaders($headers)->getJson('/api/reports/communications')->assertOk()->assertJsonPath('summary.conversations', 0)->assertJsonMissing(['body' => 'Confidential message content']);

        $adminHeaders = ['X-Organization-ID' => $organization->id];
        $this->actingAs($platformAdmin)->withHeaders($adminHeaders)->getJson('/api/conversations')->assertOk()->assertJsonCount(1, 'data')->assertJsonFragment(['title' => 'Private student discussion']);
        $this->actingAs($platformAdmin)->withHeaders($adminHeaders)->getJson('/api/conversations/'.$conversation->id.'/messages')->assertOk()->assertJsonFragment(['body' => 'Confidential message content']);
        $this->actingAs($platformAdmin)->withHeaders($adminHeaders)->get('/api/attachments/'.$attachment->id)->assertOk();
        $this->actingAs($platformAdmin)->withHeaders($adminHeaders)->getJson('/api/reports/communications')->assertOk()->assertJsonPath('summary.conversations', 1)->assertJsonPath('summary.open_reports', 0)->assertJsonMissing(['body' => 'Foreign private report message']);
    }
}
