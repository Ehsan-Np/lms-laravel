<?php

namespace Tests\Feature;

use App\Models\BotConnection;
use App\Models\Family;
use App\Models\FamilyGuardian;
use App\Models\Organization;
use App\Models\OrganizationMembership;
use App\Models\Student;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Tests\TestCase;

class AdministrativePasswordResetSecurityTest extends TestCase
{
    use RefreshDatabase;

    private function user(string $name, bool $platformAdmin = false): User
    {
        return User::create(['id' => (string) Str::ulid(), 'name' => $name, 'password' => 'old-password-long-enough', 'status' => 'active', 'password_change_required' => false, 'is_platform_admin' => $platformAdmin]);
    }

    private function organization(): Organization
    {
        return Organization::create(['id' => (string) Str::ulid(), 'name' => 'Password school', 'slug' => 'password-'.Str::lower(Str::random(7)), 'type' => 'school', 'status' => 'active']);
    }

    private function membership(Organization $org, User $user, string $role): void
    {
        OrganizationMembership::create(['id' => (string) Str::ulid(), 'organization_id' => $org->id, 'user_id' => $user->id, 'role_key' => $role, 'permissions' => [], 'status' => 'active']);
    }

    public function test_admin_password_reset_revokes_sessions_and_cannot_target_platform_admin(): void
    {
        $org = $this->organization();
        $admin = $this->user('Admin');
        $target = $this->user('Teacher');
        $platform = $this->user('Platform admin', true);
        $this->membership($org, $admin, 'organization_admin');
        $this->membership($org, $target, 'teacher');
        $this->membership($org, $platform, 'teacher');
        $oldToken = $target->createToken('old-session');
        $headers = ['X-Organization-ID' => $org->id, 'X-Organization-Role' => 'organization_admin'];
        $response = $this->actingAs($admin)->withHeaders($headers)->postJson('/api/admin/users/'.$target->id.'/reset-password', ['reason' => 'account recovery'])->assertOk();
        $this->assertTrue(Hash::check($response->json('temporary_password'), $target->fresh()->password));
        $this->assertDatabaseMissing('personal_access_tokens', ['id' => $oldToken->accessToken->id]);
        $this->assertDatabaseHas('password_reset_audits', ['target_user_id' => $target->id, 'actor_type' => 'school_admin']);
        $this->actingAs($admin)->withHeaders($headers)->postJson('/api/admin/users/'.$platform->id.'/reset-password', ['reason' => 'not allowed'])->assertForbidden();
    }

    public function test_password_reset_permissions_are_separate_and_revoke_target_sessions(): void
    {
        $org = $this->organization();
        $delegate = $this->user('Password delegate');
        $teacher = $this->user('Teacher target');
        $studentUser = $this->user('Student target');
        $membership = OrganizationMembership::create(['id' => (string) Str::ulid(), 'organization_id' => $org->id, 'user_id' => $delegate->id, 'role_key' => 'staff', 'permissions' => [], 'status' => 'active']);
        $this->membership($org, $teacher, 'teacher');
        $this->membership($org, $studentUser, 'student');
        $student = Student::create(['id' => (string) Str::ulid(), 'organization_id' => $org->id, 'user_id' => $studentUser->id, 'student_number' => 'PERMISSION-RESET-1', 'first_name' => 'Student', 'last_name' => 'Target', 'registration_status' => 'active']);
        $headers = ['X-Organization-ID' => $org->id, 'X-Organization-Role' => 'staff'];
        $userToken = $teacher->createToken('before-user-reset');
        $studentToken = $studentUser->createToken('before-student-reset');
        $this->actingAs($delegate)->withHeaders($headers)->postJson('/api/admin/users/'.$teacher->id.'/reset-password', ['reason' => 'authorized test'])->assertForbidden();
        $this->actingAs($delegate)->withHeaders($headers)->postJson('/api/students/'.$student->id.'/reset-password', ['reason' => 'authorized test'])->assertForbidden();
        $membership->update(['permissions' => ['users.password.reset' => true]]);
        $userReset = $this->actingAs($delegate)->withHeaders($headers)->postJson('/api/admin/users/'.$teacher->id.'/reset-password', ['reason' => 'authorized test'])->assertOk();
        $this->assertTrue(Hash::check($userReset->json('temporary_password'), $teacher->fresh()->password));
        $this->assertDatabaseMissing('personal_access_tokens', ['id' => $userToken->accessToken->id]);
        $this->actingAs($delegate)->withHeaders($headers)->postJson('/api/students/'.$student->id.'/reset-password', ['reason' => 'authorized test'])->assertForbidden();
        $membership->update(['permissions' => ['students.password.reset' => true]]);
        $studentReset = $this->actingAs($delegate)->withHeaders($headers)->postJson('/api/students/'.$student->id.'/reset-password', ['reason' => 'authorized test'])->assertOk();
        $this->assertTrue(Hash::check($studentReset->json('temporary_password'), $studentUser->fresh()->password));
        $this->assertDatabaseMissing('personal_access_tokens', ['id' => $studentToken->accessToken->id]);
    }

    public function test_administrator_cannot_reset_users_or_students_from_another_tenant(): void
    {
        $source = $this->organization();
        $selected = $this->organization();
        $admin = $this->user('Selected tenant admin');
        $foreignUser = $this->user('Foreign tenant account');
        $studentUser = $this->user('Foreign student account');
        $this->membership($selected, $admin, 'organization_admin');
        $this->membership($source, $foreignUser, 'teacher');
        $this->membership($source, $studentUser, 'student');
        $student = Student::create(['id' => (string) Str::ulid(), 'organization_id' => $source->id, 'user_id' => $studentUser->id, 'student_number' => 'FOREIGN-RESET-1', 'first_name' => 'Foreign', 'last_name' => 'Student', 'registration_status' => 'active']);
        $userToken = $foreignUser->createToken('foreign-account-session');
        $studentToken = $studentUser->createToken('foreign-student-session');
        $userHash = $foreignUser->password;
        $studentHash = $studentUser->password;
        $headers = ['X-Organization-ID' => $selected->id, 'X-Organization-Role' => 'organization_admin'];
        $this->actingAs($admin)->withHeaders($headers)->postJson('/api/admin/users/'.$foreignUser->id.'/reset-password', ['reason' => 'cross-tenant attempt'])->assertNotFound();
        $this->actingAs($admin)->withHeaders($headers)->postJson('/api/students/'.$student->id.'/reset-password', ['reason' => 'cross-tenant attempt'])->assertNotFound();
        $this->assertSame($userHash, $foreignUser->fresh()->password);
        $this->assertSame($studentHash, $studentUser->fresh()->password);
        $this->assertDatabaseHas('personal_access_tokens', ['id' => $userToken->accessToken->id]);
        $this->assertDatabaseHas('personal_access_tokens', ['id' => $studentToken->accessToken->id]);
        $this->assertDatabaseMissing('password_reset_audits', ['target_user_id' => $foreignUser->id]);
        $this->assertDatabaseMissing('password_reset_audits', ['target_user_id' => $studentUser->id]);
    }

    public function test_guardian_reset_revokes_student_sessions_and_respects_guardian_flag(): void
    {
        $org = $this->organization();
        $parent = $this->user('Parent');
        $deniedGuardian = $this->user('Other guardian');
        $child = $this->user('Student');
        $this->membership($org, $parent, 'guardian');
        $this->membership($org, $deniedGuardian, 'guardian');
        $family = Family::create(['id' => (string) Str::ulid(), 'organization_id' => $org->id, 'created_by' => $parent->id, 'title' => 'Family', 'registration_status' => 'approved']);
        FamilyGuardian::create(['id' => (string) Str::ulid(), 'family_id' => $family->id, 'user_id' => $parent->id, 'name' => 'Parent', 'relationship' => 'mother', 'is_primary' => true, 'can_reset_student_password' => true, 'can_pay' => true, 'can_view_financials' => true]);
        FamilyGuardian::create(['id' => (string) Str::ulid(), 'family_id' => $family->id, 'user_id' => $deniedGuardian->id, 'name' => 'Other', 'relationship' => 'guardian', 'is_primary' => false, 'can_reset_student_password' => false, 'can_pay' => false, 'can_view_financials' => false]);
        $student = Student::create(['id' => (string) Str::ulid(), 'organization_id' => $org->id, 'family_id' => $family->id, 'user_id' => $child->id, 'student_number' => 'RESET-1', 'first_name' => 'Student', 'last_name' => 'One', 'registration_status' => 'active']);
        BotConnection::create(['id' => (string) Str::ulid(), 'organization_id' => $org->id, 'user_id' => $parent->id, 'platform' => 'telegram', 'external_chat_id' => 'chat-1', 'status' => 'active', 'connected_at' => now()]);
        $token = $child->createToken('student-session');
        $headers = ['X-Organization-ID' => $org->id, 'X-Organization-Role' => 'guardian'];
        $response = $this->actingAs($parent)->withHeaders($headers)->postJson('/api/students/'.$student->id.'/reset-password', ['reason' => 'parent request'])->assertOk();
        $this->assertTrue(Hash::check($response->json('temporary_password'), $child->fresh()->password));
        $this->assertDatabaseMissing('personal_access_tokens', ['id' => $token->accessToken->id]);
        $this->actingAs($deniedGuardian)->withHeaders($headers)->postJson('/api/students/'.$student->id.'/reset-password', ['reason' => 'not authorized'])->assertForbidden();
    }
}
