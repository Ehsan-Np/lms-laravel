<?php

namespace Tests\Feature;

use App\Models\Organization;
use App\Models\OrganizationMembership;
use App\Models\User;
use App\Services\AuditLogger;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

class AuditEventTest extends TestCase
{
    use RefreshDatabase;

    private function user(string $name): User
    {
        return User::create(['id' => (string) Str::ulid(), 'name' => $name, 'password' => 'long-test-password', 'status' => 'active', 'password_change_required' => false]);
    }

    private function organization(): Organization
    {
        return Organization::create(['id' => (string) Str::ulid(), 'name' => 'Audit school', 'slug' => 'audit-'.Str::lower(Str::random(8)), 'type' => 'school', 'status' => 'active']);
    }

    public function test_school_manager_can_filter_safe_audit_data_within_the_active_tenant(): void
    {
        $org = $this->organization();
        $otherOrg = $this->organization();
        $manager = $this->user('Manager');
        OrganizationMembership::create(['id' => (string) Str::ulid(), 'organization_id' => $org->id, 'user_id' => $manager->id, 'role_key' => 'school_manager', 'permissions' => [], 'status' => 'active']);
        $this->actingAs($manager);
        $audit = app(AuditLogger::class);
        $audit->record('family.registration_resubmitted', (string) $org->id, null, ['student_count' => 2, 'phone' => '09120000000', 'nested' => ['password' => 'not-for-export', 'safe' => 'visible']]);
        $audit->record('payment.created', (string) $otherOrg->id, null, ['safe' => 'foreign']);
        $this->withHeaders(['X-Organization-ID' => $org->id, 'X-Organization-Role' => 'school_manager'])->getJson('/api/admin/audit-events?event_key=family.')->assertOk()->assertJsonPath('total', 1)->assertJsonPath('data.0.event_key', 'family.registration_resubmitted')->assertJsonPath('data.0.metadata.student_count', 2)->assertJsonPath('data.0.metadata.nested.safe', 'visible')->assertJsonMissing(['phone' => '09120000000'])->assertJsonMissing(['password' => 'not-for-export'])->assertJsonMissing(['safe' => 'foreign']);
    }

    public function test_non_privileged_member_cannot_read_or_export_audit_events(): void
    {
        $org = $this->organization();
        $teacher = $this->user('Teacher');
        OrganizationMembership::create(['id' => (string) Str::ulid(), 'organization_id' => $org->id, 'user_id' => $teacher->id, 'role_key' => 'teacher', 'permissions' => [], 'status' => 'active']);
        $headers = ['X-Organization-ID' => $org->id, 'X-Organization-Role' => 'teacher'];
        $this->actingAs($teacher)->withHeaders($headers)->getJson('/api/admin/audit-events')->assertForbidden();
        $this->actingAs($teacher)->withHeaders($headers)->get('/api/admin/audit-events/export')->assertForbidden();
    }

    public function test_audit_view_permission_grants_scoped_read_but_not_unrelated_management(): void
    {
        $org = $this->organization();
        $delegate = $this->user('Audit delegate');
        $membership = OrganizationMembership::create(['id' => (string) Str::ulid(), 'organization_id' => $org->id, 'user_id' => $delegate->id, 'role_key' => 'staff', 'permissions' => [], 'status' => 'active']);
        app(AuditLogger::class)->record('audit.permission_test', $org->id, null, ['safe' => 'tenant-local']);
        $headers = ['X-Organization-ID' => $org->id, 'X-Organization-Role' => 'staff'];
        $this->actingAs($delegate)->withHeaders($headers)->getJson('/api/admin/audit-events')->assertForbidden();
        $membership->update(['permissions' => ['audit.view' => true]]);
        $this->actingAs($delegate)->withHeaders($headers)->getJson('/api/admin/audit-events')->assertOk()->assertJsonFragment(['event_key' => 'audit.permission_test'])->assertJsonFragment(['safe' => 'tenant-local']);
        $this->actingAs($delegate)->withHeaders($headers)->getJson('/api/admin/memberships')->assertForbidden();
    }

    public function test_authorized_user_can_export_a_bounded_csv(): void
    {
        $org = $this->organization();
        $manager = $this->user('  =HYPERLINK("https://example.invalid","open")');
        OrganizationMembership::create(['id' => (string) Str::ulid(), 'organization_id' => $org->id, 'user_id' => $manager->id, 'role_key' => 'organization_admin', 'permissions' => [], 'status' => 'active']);
        $this->actingAs($manager);
        app(AuditLogger::class)->record('course.created', (string) $org->id, null, ['count' => 3, 'safe_note' => 'ordinary text']);
        $unicodeManager = $this->user("\u{00A0}+SUM(1,1)");
        OrganizationMembership::create(['id' => (string) Str::ulid(), 'organization_id' => $org->id, 'user_id' => $unicodeManager->id, 'role_key' => 'organization_admin', 'permissions' => [], 'status' => 'active']);
        $this->actingAs($unicodeManager);
        app(AuditLogger::class)->record('course.updated', (string) $org->id, null, ['count' => 4]);
        $response = $this->withHeaders(['X-Organization-ID' => $org->id, 'X-Organization-Role' => 'organization_admin'])->get('/api/admin/audit-events/export?event_key=course.');
        $csv = $response->streamedContent();
        $response->assertOk()->assertHeader('content-type', 'text/csv; charset=UTF-8');
        $this->assertStringContainsString('course.created', $csv);
        $this->assertStringContainsString('record_hash', $csv);
        $this->assertStringContainsString("'  =HYPERLINK", $csv);
        $this->assertStringContainsString("'\u{00A0}+SUM", $csv);
        $this->assertStringContainsString('ordinary text', $csv);
    }
}
