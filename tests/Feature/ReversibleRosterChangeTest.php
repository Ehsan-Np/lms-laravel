<?php

namespace Tests\Feature;

use App\Models\AuditEvent;
use App\Models\Classroom;
use App\Models\Organization;
use App\Models\OrganizationMembership;
use App\Models\RosterChangeBatch;
use App\Models\Student;
use App\Models\StudentEnrollment;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

class ReversibleRosterChangeTest extends TestCase
{
    use RefreshDatabase;

    private function setupRoster(): array
    {
        $organization = Organization::create(['id' => (string) Str::ulid(), 'name' => 'Roster batch school', 'slug' => 'roster-batch-'.Str::lower(Str::random(8)), 'type' => 'school', 'status' => 'active']);
        $manager = User::create(['id' => (string) Str::ulid(), 'name' => 'Roster manager', 'password' => 'long-test-password', 'status' => 'active', 'password_change_required' => false]);
        OrganizationMembership::create(['id' => (string) Str::ulid(), 'organization_id' => $organization->id, 'user_id' => $manager->id, 'role_key' => 'school_manager', 'permissions' => [], 'status' => 'active']);
        $student = Student::create(['id' => (string) Str::ulid(), 'organization_id' => $organization->id, 'student_number' => 'RB-001', 'first_name' => 'Test', 'last_name' => 'Learner', 'grade' => 'Grade A', 'registration_status' => 'active']);
        $previousClass = Classroom::create(['id' => (string) Str::ulid(), 'organization_id' => $organization->id, 'academic_year' => 'AY-1', 'grade' => 'Grade A', 'field_of_study' => '', 'section_name' => 'A', 'status' => 'active']);
        $targetClass = Classroom::create(['id' => (string) Str::ulid(), 'organization_id' => $organization->id, 'academic_year' => 'AY-1', 'grade' => 'Grade B', 'field_of_study' => '', 'section_name' => 'B', 'status' => 'active']);
        $previousEnrollment = StudentEnrollment::create(['id' => (string) Str::ulid(), 'organization_id' => $organization->id, 'student_id' => $student->id, 'classroom_id' => $previousClass->id, 'academic_year' => 'AY-1', 'grade' => 'Grade A', 'class_name' => 'A', 'status' => 'active', 'starts_on' => '2026-08-01']);
        $headers = ['X-Organization-ID' => $organization->id, 'X-Organization-Role' => 'school_manager'];

        return compact('organization', 'manager', 'student', 'previousClass', 'targetClass', 'previousEnrollment', 'headers');
    }

    public function test_preview_is_read_only_apply_is_audited_and_rollback_appends_a_reversal_without_reactivating_old_rows(): void
    {
        $x = $this->setupRoster();
        $beforeCount = StudentEnrollment::query()->count();
        $preview = $this->actingAs($x['manager'])->withHeaders($x['headers'])->postJson('/api/admin/classrooms/'.$x['targetClass']->id.'/roster/preview', [
            'student_ids' => [$x['student']->id], 'effective_on' => '2026-09-01',
        ])->assertOk()->assertJsonPath('mutated', false)->assertJsonPath('counts.transfer', 1);
        $this->assertSame($beforeCount, StudentEnrollment::query()->count());
        $this->assertDatabaseHas('student_enrollments', ['id' => $x['previousEnrollment']->id, 'status' => 'active', 'grade' => 'Grade A']);

        $applied = $this->postJson('/api/admin/classrooms/'.$x['targetClass']->id.'/roster/apply', [
            'student_ids' => [$x['student']->id], 'effective_on' => '2026-09-01', 'confirm_text' => 'APPLY ROSTER',
        ])->assertCreated()->assertJsonPath('batch.status', 'applied')->assertJsonPath('batch.change_count', 1);
        $batchId = $applied->json('batch.id');
        $afterApply = StudentEnrollment::query()->where('student_id', $x['student']->id)->where('status', 'active')->firstOrFail();
        $this->assertNotSame($x['previousEnrollment']->id, $afterApply->id);
        $this->assertSame($x['targetClass']->id, $afterApply->classroom_id);
        $this->assertSame('Grade B', $x['student']->fresh()->grade);
        $this->assertDatabaseHas('student_enrollments', ['id' => $x['previousEnrollment']->id, 'status' => 'inactive', 'grade' => 'Grade A', 'class_name' => 'A']);

        $this->postJson('/api/admin/roster-batches/'.$batchId.'/rollback', [
            'effective_on' => '2026-09-10', 'confirm_text' => 'ROLLBACK ROSTER',
        ])->assertOk()->assertJsonPath('batch.status', 'rolled_back');
        $this->assertDatabaseHas('student_enrollments', ['id' => $afterApply->id, 'status' => 'inactive', 'classroom_id' => $x['targetClass']->id, 'grade' => 'Grade B']);
        $restored = StudentEnrollment::query()->where('student_id', $x['student']->id)->where('status', 'active')->firstOrFail();
        $this->assertNotSame($x['previousEnrollment']->id, $restored->id);
        $this->assertSame($x['previousClass']->id, $restored->classroom_id);
        $this->assertSame('2026-09-10', $restored->starts_on->format('Y-m-d'));
        $this->assertSame('Grade A', $x['student']->fresh()->grade);
        $this->assertDatabaseHas('roster_change_batches', ['id' => $batchId, 'status' => 'rolled_back', 'actor_id' => $x['manager']->id]);
        $this->assertSame(2, AuditEvent::query()->whereIn('event_key', ['roster.batch.applied', 'roster.batch.rolled_back'])->count());
    }

    public function test_batch_history_is_paginated_tenant_scoped_and_management_only(): void
    {
        $x = $this->setupRoster();
        $batchId = $this->actingAs($x['manager'])->withHeaders($x['headers'])->postJson('/api/admin/classrooms/'.$x['targetClass']->id.'/roster/apply', [
            'student_ids' => [$x['student']->id], 'effective_on' => '2026-09-01', 'confirm_text' => 'APPLY ROSTER',
        ])->assertCreated()->json('batch.id');

        $this->getJson('/api/admin/roster-batches?classroom_id='.$x['targetClass']->id)
            ->assertOk()->assertJsonPath('data.0.id', $batchId)->assertJsonPath('data.0.status', 'applied');

        $foreign = Organization::create(['id' => (string) Str::ulid(), 'name' => 'Another school', 'slug' => 'another-'.Str::lower(Str::random(8)), 'type' => 'school', 'status' => 'active']);
        $foreignManager = User::create(['id' => (string) Str::ulid(), 'name' => 'Other manager', 'password' => 'long-test-password', 'status' => 'active', 'password_change_required' => false]);
        OrganizationMembership::create(['id' => (string) Str::ulid(), 'organization_id' => $foreign->id, 'user_id' => $foreignManager->id, 'role_key' => 'school_manager', 'permissions' => [], 'status' => 'active']);
        $this->actingAs($foreignManager)->withHeaders(['X-Organization-ID' => $foreign->id, 'X-Organization-Role' => 'school_manager'])
            ->getJson('/api/admin/roster-batches')->assertOk()->assertJsonCount(0, 'data')->assertDontSee($batchId);

        $teacher = User::create(['id' => (string) Str::ulid(), 'name' => 'Teacher history denied', 'password' => 'long-test-password', 'status' => 'active', 'password_change_required' => false]);
        OrganizationMembership::create(['id' => (string) Str::ulid(), 'organization_id' => $x['organization']->id, 'user_id' => $teacher->id, 'role_key' => 'teacher', 'permissions' => [], 'status' => 'active']);
        $this->actingAs($teacher)->withHeaders(['X-Organization-ID' => $x['organization']->id, 'X-Organization-Role' => 'teacher'])
            ->getJson('/api/admin/roster-batches')->assertForbidden();
    }

    public function test_rollback_refuses_to_overwrite_a_later_roster_change(): void
    {
        $x = $this->setupRoster();
        $batchId = $this->actingAs($x['manager'])->withHeaders($x['headers'])->postJson('/api/admin/classrooms/'.$x['targetClass']->id.'/roster/apply', [
            'student_ids' => [$x['student']->id], 'effective_on' => '2026-09-01', 'confirm_text' => 'APPLY ROSTER',
        ])->assertCreated()->json('batch.id');
        $laterClass = Classroom::create(['id' => (string) Str::ulid(), 'organization_id' => $x['organization']->id, 'academic_year' => 'AY-1', 'grade' => 'Grade C', 'field_of_study' => '', 'section_name' => 'C', 'status' => 'active']);
        StudentEnrollment::query()->where('student_id', $x['student']->id)->where('status', 'active')->update(['status' => 'inactive', 'ends_on' => '2026-09-05']);
        StudentEnrollment::create(['id' => (string) Str::ulid(), 'organization_id' => $x['organization']->id, 'student_id' => $x['student']->id, 'classroom_id' => $laterClass->id, 'academic_year' => 'AY-1', 'grade' => 'Grade C', 'class_name' => 'C', 'status' => 'active', 'starts_on' => '2026-09-05']);

        $this->postJson('/api/admin/roster-batches/'.$batchId.'/rollback', [
            'effective_on' => '2026-09-10', 'confirm_text' => 'ROLLBACK ROSTER',
        ])->assertStatus(409);
        $this->assertDatabaseHas('roster_change_batches', ['id' => $batchId, 'status' => 'applied', 'rolled_back_at' => null]);
        $this->assertDatabaseHas('student_enrollments', ['student_id' => $x['student']->id, 'classroom_id' => $laterClass->id, 'status' => 'active']);
    }

    public function test_preview_and_apply_are_tenant_scoped_and_require_explicit_confirmation(): void
    {
        $x = $this->setupRoster();
        $foreign = Organization::create(['id' => (string) Str::ulid(), 'name' => 'Foreign school', 'slug' => 'foreign-'.Str::lower(Str::random(8)), 'type' => 'school', 'status' => 'active']);
        $foreignStudent = Student::create(['id' => (string) Str::ulid(), 'organization_id' => $foreign->id, 'student_number' => 'FOREIGN-1', 'first_name' => 'Foreign', 'last_name' => 'Learner', 'grade' => 'Grade A', 'registration_status' => 'active']);

        $this->actingAs($x['manager'])->withHeaders($x['headers'])->postJson('/api/admin/classrooms/'.$x['targetClass']->id.'/roster/preview', [
            'student_ids' => [$foreignStudent->id], 'effective_on' => '2026-09-01',
        ])->assertStatus(422);
        $this->postJson('/api/admin/classrooms/'.$x['targetClass']->id.'/roster/apply', [
            'student_ids' => [$x['student']->id], 'effective_on' => '2026-09-01', 'confirm_text' => 'wrong',
        ])->assertStatus(422);
        $this->assertSame(1, StudentEnrollment::query()->count());
        $this->assertSame(0, RosterChangeBatch::query()->count());

        $teacher = User::create(['id' => (string) Str::ulid(), 'name' => 'No roster permission', 'password' => 'long-test-password', 'status' => 'active', 'password_change_required' => false]);
        OrganizationMembership::create(['id' => (string) Str::ulid(), 'organization_id' => $x['organization']->id, 'user_id' => $teacher->id, 'role_key' => 'teacher', 'permissions' => [], 'status' => 'active']);
        $teacherHeaders = ['X-Organization-ID' => $x['organization']->id, 'X-Organization-Role' => 'teacher'];
        $this->actingAs($teacher)->withHeaders($teacherHeaders)->postJson('/api/admin/classrooms/'.$x['targetClass']->id.'/roster/apply', [
            'student_ids' => [$x['student']->id], 'effective_on' => '2026-09-01', 'confirm_text' => 'APPLY ROSTER',
        ])->assertForbidden();
        $this->assertSame(1, StudentEnrollment::query()->count());
        $this->assertSame(0, RosterChangeBatch::query()->count());
    }
}
