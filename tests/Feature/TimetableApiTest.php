<?php

namespace Tests\Feature;

use App\Models\Classroom;
use App\Models\Organization;
use App\Models\OrganizationMembership;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

class TimetableApiTest extends TestCase
{
    use RefreshDatabase;

    private function organization(): Organization
    {
        return Organization::create([
            'id' => (string) Str::ulid(),
            'name' => 'Timetable test school',
            'slug' => 'timetable-'.Str::lower(Str::random(8)),
            'type' => 'school',
            'status' => 'active',
        ]);
    }

    private function user(string $name): User
    {
        return User::create([
            'id' => (string) Str::ulid(),
            'name' => $name,
            'password' => 'test-password-at-least-12',
            'status' => 'active',
            'password_change_required' => false,
        ]);
    }

    private function membership(Organization $organization, User $user, string $role, array $permissions = []): void
    {
        OrganizationMembership::create([
            'id' => (string) Str::ulid(),
            'organization_id' => $organization->id,
            'user_id' => $user->id,
            'role_key' => $role,
            'permissions' => $permissions,
            'status' => 'active',
        ]);
    }

    public function test_manager_can_save_generate_edit_publish_and_view_a_versioned_timetable(): void
    {
        $organization = $this->organization();
        $manager = $this->user('Timetable manager');
        $teacher = $this->user('Timetable teacher');
        $this->membership($organization, $manager, 'staff', ['timetable.manage' => true]);
        $this->membership($organization, $teacher, 'teacher');
        $classroom = Classroom::create([
            'id' => (string) Str::ulid(),
            'organization_id' => $organization->id,
            'academic_year' => '1405-1406',
            'grade' => '7',
            'field_of_study' => '',
            'section_name' => 'الف',
            'status' => 'active',
        ]);
        $headers = ['X-Organization-ID' => $organization->id, 'X-Organization-Role' => 'staff'];

        $this->actingAs($manager)->withHeaders($headers)->getJson('/api/admin/timetable/config?academic_year=1405-1406')
            ->assertOk()->assertJsonPath('config_version', 0);
        $this->actingAs($manager)->withHeaders($headers)->getJson('/api/admin/timetable/runs?academic_year=1405-1406')
            ->assertOk()->assertJsonCount(0, 'data');

        $saved = $this->actingAs($manager)->withHeaders($headers)->putJson('/api/admin/timetable/config', [
            'academic_year' => '1405-1406',
            'periods' => [
                ['day_of_week' => 0, 'period_number' => 1, 'label' => 'زنگ ۱', 'starts_at' => '08:00', 'ends_at' => '08:45', 'is_teaching' => true],
                ['day_of_week' => 1, 'period_number' => 1, 'label' => 'زنگ ۱', 'starts_at' => '08:00', 'ends_at' => '08:45', 'is_teaching' => true],
            ],
            'rooms' => [],
            'assignments' => [[
                'classroom_id' => $classroom->id,
                'teacher_user_id' => $teacher->id,
                'subject' => 'ریاضی',
                'weekly_sessions' => 1,
                'max_per_day' => 1,
                'difficulty' => 3,
            ]],
        ])->assertOk()->assertJsonPath('config_version', 1);

        $configuration = $this->actingAs($manager)->withHeaders($headers)->getJson('/api/admin/timetable/config?academic_year=1405-1406')
            ->assertOk()->assertJsonCount(2, 'periods')->assertJsonCount(1, 'assignments')->json();
        $periodIds = array_column($configuration['periods'], 'id');
        $this->assertCount(2, $periodIds);

        $generated = $this->actingAs($manager)->withHeaders($headers)->postJson('/api/admin/timetable/generate', ['academic_year' => '1405-1406'])
            ->assertCreated()->assertJsonPath('run.status', 'draft')->assertJsonCount(1, 'entries');
        $runId = $generated->json('run.id');
        $entryId = $generated->json('entries.0.id');
        $this->actingAs($manager)->withHeaders($headers)->getJson('/api/admin/timetable/runs/'.$runId)
            ->assertOk()->assertJsonCount(1, 'entries');

        $currentPeriod = $generated->json('entries.0.timetable_period_id');
        $newPeriod = collect($periodIds)->first(fn (string $periodId) => $periodId !== $currentPeriod);
        $this->assertNotNull($newPeriod);
        $this->actingAs($manager)->withHeaders($headers)->putJson('/api/admin/timetable/runs/'.$runId.'/entries/'.$entryId, [
            'timetable_period_id' => $newPeriod,
            'room_id' => null,
        ])->assertOk();

        $this->actingAs($manager)->withHeaders($headers)->postJson('/api/admin/timetable/runs/'.$runId.'/publish')
            ->assertOk()->assertJsonPath('run_id', $runId);
        $this->actingAs($manager)->withHeaders($headers)->getJson('/api/timetable')
            ->assertOk()->assertJsonPath('run.id', $runId)->assertJsonCount(1, 'data')->assertJsonPath('data.0.teacher_name', 'Timetable teacher');
        $this->actingAs($manager)->withHeaders($headers)->getJson('/api/admin/timetable/runs?academic_year=1405-1406')
            ->assertOk()->assertJsonPath('data.0.status', 'published');
    }

    public function test_staff_without_timetable_permission_cannot_manage_or_view_schedule(): void
    {
        $organization = $this->organization();
        $staff = $this->user('Unprivileged staff');
        $this->membership($organization, $staff, 'staff');
        $headers = ['X-Organization-ID' => $organization->id, 'X-Organization-Role' => 'staff'];

        $this->actingAs($staff)->withHeaders($headers)->getJson('/api/admin/timetable/config?academic_year=1405-1406')->assertForbidden();
        $this->actingAs($staff)->withHeaders($headers)->getJson('/api/timetable')->assertForbidden();
    }
}
