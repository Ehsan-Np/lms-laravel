<?php

namespace Tests\Feature;

use App\Models\Organization;
use App\Models\OrganizationMembership;
use App\Models\Student;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

class SensitiveManualDeletionTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['privacy.manual_case_erasure_enabled' => true]);
    }

    private function organization(string $name): Organization
    {
        return Organization::create([
            'id' => (string) Str::ulid(), 'name' => $name,
            'slug' => Str::slug($name).'-'.Str::lower(Str::random(8)), 'type' => 'school', 'status' => 'active',
        ]);
    }

    private function user(string $name): User
    {
        return User::create([
            'id' => (string) Str::ulid(), 'name' => $name, 'password' => 'long-test-password',
            'status' => 'active', 'password_change_required' => false,
        ]);
    }

    private function membership(Organization $organization, User $user, string $role): void
    {
        OrganizationMembership::create([
            'id' => (string) Str::ulid(), 'organization_id' => $organization->id,
            'user_id' => $user->id, 'role_key' => $role, 'permissions' => [], 'status' => 'active',
        ]);
    }

    private function headers(Organization $organization, string $role = 'school_manager'): array
    {
        return ['X-Organization-ID' => $organization->id, 'X-Organization-Role' => $role];
    }

    private function student(Organization $organization, string $number, array $profiles = []): Student
    {
        return Student::create(array_merge([
            'id' => (string) Str::ulid(), 'organization_id' => $organization->id,
            'student_number' => $number, 'first_name' => 'Test', 'last_name' => 'Sensitive '.$number,
            'grade' => 'grade-7', 'registration_status' => 'active',
        ], $profiles));
    }

    private function disciplinaryRecord(Organization $organization, Student $student): string
    {
        $id = (string) Str::ulid();
        DB::table('disciplinary_records')->insert([
            'id' => $id, 'organization_id' => $organization->id, 'student_id' => $student->id,
            'classroom_id' => null, 'incident_date' => now()->subDays(5)->toDateString(), 'category' => 'conduct',
            'summary' => 'Sensitive manual delete fixture', 'details' => 'Do not retain this case after authorized deletion.',
            'action_taken' => null, 'status' => 'closed', 'follow_up_on' => null, 'archived_at' => null,
            'archived_by' => null, 'archive_reason' => null, 'created_by' => null, 'updated_by' => null,
            'created_at' => now(), 'updated_at' => now(),
        ]);

        return $id;
    }

    private function followup(Organization $organization, Student $student): string
    {
        $policyId = (string) Str::ulid();
        DB::table('attendance_repeated_absence_policies')->insert([
            'id' => $policyId, 'organization_id' => $organization->id, 'enabled' => true,
            'lookback_days' => 30, 'threshold' => 3, 'threshold_mode' => 'count', 'measurement_unit' => 'days',
            'scope_mode' => 'classroom', 'count_excused' => false, 'count_late' => true,
            'late_weight' => 0.5, 'follow_up_action' => 'report_only', 'cooldown_days' => 7,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $id = (string) Str::ulid();
        DB::table('attendance_repeated_absence_followups')->insert([
            'id' => $id, 'organization_id' => $organization->id, 'policy_id' => $policyId,
            'student_id' => $student->id, 'source_event_id' => null, 'created_by' => null,
            'assigned_to_membership_id' => null, 'acknowledged_by' => null, 'status' => 'resolved',
            'contact_method' => 'phone', 'contact_result' => 'Manual-delete fixture detail', 'context_note' => null,
            'acknowledged_at' => null, 'last_contacted_at' => now(), 'closed_at' => now(),
            'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('attendance_repeated_absence_followup_actions')->insert([
            'id' => (string) Str::ulid(), 'organization_id' => $organization->id, 'followup_id' => $id,
            'actor_user_id' => null, 'assigned_to_membership_id' => null, 'action_key' => 'contact',
            'from_status' => 'open', 'to_status' => 'resolved', 'contact_method' => 'phone',
            'encrypted_detail' => Crypt::encryptString('Historical sensitive contact detail'), 'created_at' => now(),
        ]);

        return $id;
    }

    public function test_school_manager_can_manually_clear_sensitive_student_profiles_with_reason_and_audit(): void
    {
        $organization = $this->organization('Profile deletion school');
        $manager = $this->user('Profile deletion manager');
        $this->membership($organization, $manager, 'school_manager');
        $student = $this->student($organization, 'PROFILE-1', [
            'health_profile' => ['notes' => 'Sensitive health data'],
            'insurance_profile' => ['basic' => ['provider' => 'Sensitive insurance data']],
            'support_profile' => ['notes' => 'Sensitive support data'],
        ]);

        $this->actingAs($manager)->withHeaders($this->headers($organization))
            ->deleteJson('/api/admin/students/'.$student->id.'/sensitive-profile', ['reason' => 'No longer required by school', 'confirmation' => 'DELETE'])
            ->assertOk()->assertJsonPath('status', 'sensitive_profile_erased');

        $student->refresh();
        $this->assertNull($student->health_profile);
        $this->assertNull($student->insurance_profile);
        $this->assertNull($student->support_profile);
        $this->assertDatabaseHas('audit_events', ['organization_id' => $organization->id, 'event_key' => 'student.sensitive_profile.erased', 'subject_id' => $student->id]);
        $audit = DB::table('audit_events')->where('event_key', 'student.sensitive_profile.erased')->first();
        $this->assertStringContainsString('No longer required by school', json_encode($audit->metadata));
    }

    public function test_sensitive_manual_deletion_requires_manager_confirmation_and_same_tenant_record(): void
    {
        $organization = $this->organization('Manual deletion school');
        $otherOrganization = $this->organization('Foreign manual deletion school');
        $manager = $this->user('Deletion manager');
        $staff = $this->user('Deletion staff');
        $this->membership($organization, $manager, 'school_manager');
        $this->membership($organization, $staff, 'staff');
        $foreignStudent = $this->student($otherOrganization, 'FOREIGN-PROFILE', ['health_profile' => ['notes' => 'Foreign']]);

        $this->actingAs($staff)->withHeaders($this->headers($organization, 'staff'))
            ->deleteJson('/api/admin/students/'.$foreignStudent->id.'/sensitive-profile', ['reason' => 'Valid reason text', 'confirmation' => 'DELETE'])
            ->assertForbidden();
        $this->actingAs($manager)->withHeaders($this->headers($organization))
            ->deleteJson('/api/admin/students/'.$foreignStudent->id.'/sensitive-profile', ['reason' => 'Valid reason text', 'confirmation' => 'DELETE'])
            ->assertNotFound();
        $this->actingAs($manager)->withHeaders($this->headers($organization))
            ->deleteJson('/api/admin/students/'.$foreignStudent->id.'/sensitive-profile', ['reason' => 'short', 'confirmation' => 'NO'])
            ->assertUnprocessable();
        $this->assertNotNull($foreignStudent->fresh()->health_profile);
    }

    public function test_case_erasure_is_blocked_until_school_signoff_without_mutating_cases_or_history(): void
    {
        config(['privacy.manual_case_erasure_enabled' => false]);
        $organization = $this->organization('Case deletion pending signoff');
        $manager = $this->user('Pending signoff manager');
        $this->membership($organization, $manager, 'school_manager');
        $student = $this->student($organization, 'PENDING-1');
        $recordId = $this->disciplinaryRecord($organization, $student);
        $followupId = $this->followup($organization, $student);
        $appealId = (string) Str::ulid();
        DB::table('disciplinary_appeals')->insert([
            'id' => $appealId, 'organization_id' => $organization->id, 'record_id' => $recordId,
            'appellant_id' => $manager->id, 'reason' => 'Pending sign-off appeal', 'status' => 'pending',
            'resolution' => null, 'resolved_by' => null, 'resolved_at' => null,
            'created_at' => now(), 'updated_at' => now(),
        ]);

        $this->actingAs($manager)->withHeaders($this->headers($organization))
            ->deleteJson('/api/admin/discipline/records/'.$recordId.'/sensitive-data', ['reason' => 'Awaiting written school approval', 'confirmation' => 'DELETE'])
            ->assertStatus(409);
        $this->actingAs($manager)->withHeaders($this->headers($organization))
            ->deleteJson('/api/admin/attendance/repeated-absence-followups/'.$followupId.'/sensitive-data', ['reason' => 'Awaiting written school approval', 'confirmation' => 'DELETE'])
            ->assertStatus(409);

        $this->assertDatabaseHas('disciplinary_records', ['id' => $recordId]);
        $this->assertDatabaseHas('disciplinary_appeals', ['id' => $appealId]);
        $this->assertDatabaseHas('attendance_repeated_absence_followups', ['id' => $followupId]);
        $this->assertDatabaseHas('attendance_repeated_absence_followup_actions', ['followup_id' => $followupId]);
        $this->assertDatabaseMissing('audit_events', ['event_key' => 'discipline.record.manually_erased', 'subject_id' => $recordId]);
        $this->assertDatabaseMissing('audit_events', ['event_key' => 'attendance.repeated_absence_followup.manually_erased', 'subject_id' => $followupId]);
    }

    public function test_sensitive_case_erasure_is_manual_audited_hold_aware_and_removes_child_history(): void
    {
        $organization = $this->organization('Case deletion school');
        $foreignOrganization = $this->organization('Foreign case deletion school');
        $manager = $this->user('Case deletion manager');
        $this->membership($organization, $manager, 'school_manager');
        $student = $this->student($organization, 'CASE-1');
        $foreignStudent = $this->student($foreignOrganization, 'FOREIGN-CASE-1');
        $foreignRecordId = $this->disciplinaryRecord($foreignOrganization, $foreignStudent);
        $recordId = $this->disciplinaryRecord($organization, $student);

        $this->actingAs($manager)->withHeaders($this->headers($organization))
            ->deleteJson('/api/admin/discipline/records/'.$foreignRecordId.'/sensitive-data', ['reason' => 'Foreign case cannot be deleted', 'confirmation' => 'DELETE'])
            ->assertNotFound();
        $this->assertDatabaseHas('disciplinary_records', ['id' => $foreignRecordId]);
        $appealId = (string) Str::ulid();
        DB::table('disciplinary_appeals')->insert([
            'id' => $appealId, 'organization_id' => $organization->id, 'record_id' => $recordId,
            'appellant_id' => $manager->id, 'reason' => 'Test appeal', 'status' => 'pending',
            'resolution' => null, 'resolved_by' => null, 'resolved_at' => null,
            'created_at' => now(), 'updated_at' => now(),
        ]);

        $this->actingAs($manager)->withHeaders($this->headers($organization))
            ->deleteJson('/api/admin/discipline/records/'.$recordId.'/sensitive-data', ['reason' => 'School-approved manual removal', 'confirmation' => 'DELETE'])
            ->assertOk()->assertJsonPath('dependent_appeals_removed', 1);
        $this->assertDatabaseMissing('disciplinary_records', ['id' => $recordId]);
        $this->assertDatabaseMissing('disciplinary_appeals', ['id' => $appealId]);
        $this->assertDatabaseHas('audit_events', ['organization_id' => $organization->id, 'event_key' => 'discipline.record.manually_erased', 'subject_id' => $recordId]);

        $foreignFollowupId = $this->followup($foreignOrganization, $foreignStudent);
        $this->actingAs($manager)->withHeaders($this->headers($organization))
            ->deleteJson('/api/admin/attendance/repeated-absence-followups/'.$foreignFollowupId.'/sensitive-data', ['reason' => 'Foreign case cannot be deleted', 'confirmation' => 'DELETE'])
            ->assertNotFound();
        $this->assertDatabaseHas('attendance_repeated_absence_followups', ['id' => $foreignFollowupId]);

        $followupId = $this->followup($organization, $student);
        DB::table('sensitive_retention_holds')->insert([
            'id' => (string) Str::ulid(), 'organization_id' => $organization->id, 'category' => 'contact_followup',
            'record_id' => $followupId, 'reason' => Crypt::encryptString('Active legal hold'), 'placed_by' => $manager->id,
            'placed_at' => now(), 'released_by' => null, 'released_at' => null, 'release_reason' => null,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->actingAs($manager)->withHeaders($this->headers($organization))
            ->deleteJson('/api/admin/attendance/repeated-absence-followups/'.$followupId.'/sensitive-data', ['reason' => 'School-approved manual removal', 'confirmation' => 'DELETE'])
            ->assertStatus(409);
        $this->assertDatabaseHas('attendance_repeated_absence_followups', ['id' => $followupId]);

        DB::table('sensitive_retention_holds')->where('record_id', $followupId)->update(['released_at' => now(), 'released_by' => $manager->id]);
        $this->actingAs($manager)->withHeaders($this->headers($organization))
            ->deleteJson('/api/admin/attendance/repeated-absence-followups/'.$followupId.'/sensitive-data', ['reason' => 'School-approved manual removal', 'confirmation' => 'DELETE'])
            ->assertOk()->assertJsonPath('dependent_actions_removed', 1);
        $this->assertDatabaseMissing('attendance_repeated_absence_followups', ['id' => $followupId]);
        $this->assertDatabaseMissing('attendance_repeated_absence_followup_actions', ['followup_id' => $followupId]);
        $this->assertDatabaseHas('audit_events', ['organization_id' => $organization->id, 'event_key' => 'attendance.repeated_absence_followup.manually_erased', 'subject_id' => $followupId]);
    }
}
