<?php

namespace Tests\Feature;

use App\Models\Organization;
use App\Models\OrganizationMembership;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

class AnnouncementManagementTest extends TestCase
{
    use RefreshDatabase;

    private function user(string $name): User
    {
        return User::create(['id' => (string) Str::ulid(), 'name' => $name, 'password' => 'long-test-password', 'status' => 'active', 'password_change_required' => false]);
    }

    private function membership(Organization $org, User $user, string $role, array $permissions = []): void
    {
        OrganizationMembership::create(['id' => (string) Str::ulid(), 'organization_id' => $org->id, 'user_id' => $user->id, 'role_key' => $role, 'permissions' => $permissions, 'status' => 'active']);
    }

    private function org(): Organization
    {
        return Organization::create(['id' => (string) Str::ulid(), 'name' => 'Announcement school', 'slug' => 'announce-'.Str::lower(Str::random(8)), 'type' => 'school', 'status' => 'active']);
    }

    public function test_author_can_schedule_and_edit_before_publication_then_only_target_audience_is_notified(): void
    {
        $org = $this->org();
        $teacher = $this->user('Publisher');
        $student = $this->user('Student');
        $staff = $this->user('Staff');
        $this->membership($org, $teacher, 'teacher', ['comms.publish' => true]);
        $this->membership($org, $student, 'student');
        $this->membership($org, $staff, 'staff');
        $headers = ['X-Organization-ID' => $org->id, 'X-Organization-Role' => 'teacher'];
        $this->actingAs($staff)->withHeaders(['X-Organization-ID' => $org->id, 'X-Organization-Role' => 'staff'])->postJson('/api/announcements', ['title' => 'Unauthorized', 'body' => 'No permission', 'audience' => ['student']])->assertForbidden();
        $created = $this->actingAs($teacher)->withHeaders($headers)->postJson('/api/announcements', ['title' => 'Exam schedule', 'body' => 'Next Monday', 'audience' => ['student'], 'channels' => ['in_app'], 'scheduled_at' => now()->addDay()->toIso8601String()])->assertCreated()->assertJsonPath('announcement.status', 'scheduled');
        $id = $created->json('announcement.id');
        $this->actingAs($teacher)->withHeaders($headers)->getJson('/api/admin/announcements?status=scheduled')->assertOk()->assertJsonPath('total', 1);
        $this->actingAs($teacher)->withHeaders($headers)->patchJson('/api/announcements/'.$id, ['title' => 'Exam schedule updated', 'body' => 'Next Tuesday', 'audience' => ['student'], 'channels' => ['in_app'], 'scheduled_at' => null])->assertOk()->assertJsonPath('announcement.status', 'published');
        $this->assertDatabaseHas('lms_notifications', ['recipient_id' => $student->id, 'event_key' => 'announcement.published']);
        $this->assertDatabaseMissing('lms_notifications', ['recipient_id' => $staff->id, 'event_key' => 'announcement.published']);
        $this->actingAs($teacher)->withHeaders($headers)->patchJson('/api/announcements/'.$id, ['title' => 'Changed again', 'body' => 'Not allowed', 'audience' => ['student']])->assertStatus(409);
    }

    public function test_creator_can_delete_scheduled_but_not_published_announcement(): void
    {
        $org = $this->org();
        $teacher = $this->user('Publisher');
        $this->membership($org, $teacher, 'teacher', ['comms.publish' => true]);
        $headers = ['X-Organization-ID' => $org->id, 'X-Organization-Role' => 'teacher'];
        $created = $this->actingAs($teacher)->withHeaders($headers)->postJson('/api/announcements', ['title' => 'Future', 'body' => 'Future notice', 'audience' => ['guardian'], 'scheduled_at' => now()->addDays(2)->toIso8601String()])->assertCreated();
        $id = $created->json('announcement.id');
        $this->actingAs($teacher)->withHeaders($headers)->deleteJson('/api/announcements/'.$id)->assertOk();
        $this->assertSoftDeleted('announcements', ['id' => $id]);
        $published = $this->actingAs($teacher)->withHeaders($headers)->postJson('/api/announcements', ['title' => 'Now', 'body' => 'Published', 'audience' => ['guardian']])->assertCreated();
        $publishedId = $published->json('announcement.id');
        $this->actingAs($teacher)->withHeaders($headers)->deleteJson('/api/announcements/'.$publishedId)->assertStatus(409);
    }
}
