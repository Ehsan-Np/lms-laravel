<?php

namespace Tests\Feature;

use App\Models\Conversation;
use App\Models\Organization;
use App\Models\OrganizationMembership;
use App\Models\Student;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

class StudentConversationAuthorizationTest extends TestCase
{
    use RefreshDatabase;

    public function test_student_can_only_list_and_open_student_support_conversations_for_their_own_active_record(): void
    {
        $organization = Organization::create(['id' => (string) Str::ulid(), 'name' => 'Student conversation school', 'slug' => 'student-chat-'.Str::lower(Str::random(7)), 'type' => 'school', 'status' => 'active']);
        $studentUser = User::create(['id' => (string) Str::ulid(), 'name' => 'Student user', 'password' => 'long-test-password', 'status' => 'active', 'password_change_required' => false]);
        $otherUser = User::create(['id' => (string) Str::ulid(), 'name' => 'Other student user', 'password' => 'long-test-password', 'status' => 'active', 'password_change_required' => false]);
        $manager = User::create(['id' => (string) Str::ulid(), 'name' => 'School manager', 'password' => 'long-test-password', 'status' => 'active', 'password_change_required' => false]);
        OrganizationMembership::create(['id' => (string) Str::ulid(), 'organization_id' => $organization->id, 'user_id' => $studentUser->id, 'role_key' => 'student', 'permissions' => [], 'status' => 'active']);
        $ownStudent = Student::create(['id' => (string) Str::ulid(), 'organization_id' => $organization->id, 'user_id' => $studentUser->id, 'student_number' => 'OWN-'.Str::upper(Str::random(6)), 'first_name' => 'Own', 'last_name' => 'Student', 'registration_status' => 'active']);
        $otherStudent = Student::create(['id' => (string) Str::ulid(), 'organization_id' => $organization->id, 'user_id' => $otherUser->id, 'student_number' => 'OTHER-'.Str::upper(Str::random(6)), 'first_name' => 'Other', 'last_name' => 'Student', 'registration_status' => 'active']);
        $ownConversation = Conversation::create(['id' => (string) Str::ulid(), 'organization_id' => $organization->id, 'type' => 'student_support', 'title' => 'Own support', 'student_id' => $ownStudent->id, 'created_by' => $manager->id]);
        $otherConversation = Conversation::create(['id' => (string) Str::ulid(), 'organization_id' => $organization->id, 'type' => 'student_support', 'title' => 'Other support', 'student_id' => $otherStudent->id, 'created_by' => $manager->id]);
        $ownConversation->members()->attach($studentUser->id, ['member_role' => 'member']);
        $otherConversation->members()->attach($studentUser->id, ['member_role' => 'member']);
        $headers = ['X-Organization-ID' => $organization->id, 'X-Organization-Role' => 'student'];

        $this->actingAs($studentUser)->withHeaders($headers)
            ->getJson('/api/conversations')
            ->assertOk()->assertJsonCount(1, 'data')->assertJsonFragment(['title' => 'Own support'])->assertJsonMissing(['title' => 'Other support']);
        $this->actingAs($studentUser)->withHeaders($headers)
            ->getJson('/api/conversations/'.$ownConversation->id.'/messages')
            ->assertOk();
        $this->actingAs($studentUser)->withHeaders($headers)
            ->getJson('/api/conversations/'.$otherConversation->id.'/messages')
            ->assertForbidden();
    }
}
