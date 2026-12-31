<?php

namespace Tests\Feature;

use App\Models\GradeReportPeriod;
use App\Models\Organization;
use App\Models\OrganizationMembership;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

class GradeReportPeriodApiTest extends TestCase
{
    use RefreshDatabase;

    private function user(string $name): User
    {
        return User::create(['id' => (string) Str::ulid(), 'name' => $name, 'password' => 'long-test-password', 'status' => 'active', 'password_change_required' => false]);
    }

    private function organization(string $name): Organization
    {
        return Organization::create(['id' => (string) Str::ulid(), 'name' => $name, 'slug' => Str::slug($name).'-'.Str::lower(Str::random(8)), 'type' => 'school', 'status' => 'active']);
    }

    private function membership(Organization $organization, User $user, string $role, array $permissions = []): void
    {
        OrganizationMembership::create(['id' => (string) Str::ulid(), 'organization_id' => $organization->id, 'user_id' => $user->id, 'role_key' => $role, 'permissions' => $permissions, 'status' => 'active']);
    }

    private function payload(array $overrides = []): array
    {
        return array_merge([
            'academic_year' => '1405-1406',
            'name' => 'نوبت اول سفارشی',
            'period_type' => 'custom',
            'starts_on' => '2026-09-23',
            'ends_on' => '2027-01-20',
        ], $overrides);
    }

    public function test_school_manager_can_create_list_update_and_archive_custom_report_period(): void
    {
        $organization = $this->organization('Grade periods');
        $manager = $this->user('School manager');
        $this->membership($organization, $manager, 'school_manager');
        $headers = ['X-Organization-ID' => $organization->id, 'X-Organization-Role' => 'school_manager'];

        $created = $this->actingAs($manager)->withHeaders($headers)->postJson('/api/admin/gradebook/periods', $this->payload([
            'regulation_profile' => 'iran-lower-secondary',
            'regulation_version' => 'school-approved-1405-1406',
            'regulation_source' => 'تأییدشده توسط مسئول آموزشی مدرسه',
        ]))->assertCreated()->assertJsonPath('period.period_type', 'custom')->assertJsonPath('period.name', 'نوبت اول سفارشی');
        $id = $created->json('period.id');
        $this->assertDatabaseHas('grade_report_periods', ['id' => $id, 'organization_id' => $organization->id, 'status' => 'active']);

        $this->actingAs($manager)->withHeaders($headers)->getJson('/api/admin/gradebook/periods?academic_year=1405-1406')->assertOk()->assertJsonCount(1, 'data');
        $this->actingAs($manager)->withHeaders($headers)->putJson('/api/admin/gradebook/periods/'.$id, $this->payload([
            'name' => 'ارزشیابی میان‌دوره',
            'period_type' => 'regular',
            'starts_on' => '2026-11-01',
            'ends_on' => '2027-02-01',
        ]))->assertOk()->assertJsonPath('period.name', 'ارزشیابی میان‌دوره');
        $this->actingAs($manager)->withHeaders($headers)->deleteJson('/api/admin/gradebook/periods/'.$id)->assertOk()->assertJsonPath('period.status', 'archived');
        $this->actingAs($manager)->withHeaders($headers)->getJson('/api/admin/gradebook/periods')->assertOk()->assertJsonCount(0, 'data');
        $this->actingAs($manager)->withHeaders($headers)->getJson('/api/admin/gradebook/periods?status=all')->assertOk()->assertJsonCount(1, 'data');
    }

    public function test_custom_periods_allow_overlaps_but_enforce_date_order_and_unique_names_per_year(): void
    {
        $organization = $this->organization('Overlapping periods');
        $manager = $this->user('School manager');
        $this->membership($organization, $manager, 'school_manager');
        $headers = ['X-Organization-ID' => $organization->id, 'X-Organization-Role' => 'school_manager'];

        $this->actingAs($manager)->withHeaders($headers)->postJson('/api/admin/gradebook/periods', $this->payload())->assertCreated();
        $this->actingAs($manager)->withHeaders($headers)->postJson('/api/admin/gradebook/periods', $this->payload([
            'name' => 'پروژهٔ میان‌دوره', 'starts_on' => '2026-12-01', 'ends_on' => '2027-02-15',
        ]))->assertCreated();
        $this->actingAs($manager)->withHeaders($headers)->postJson('/api/admin/gradebook/periods', $this->payload([
            'name' => 'بازهٔ وارونه', 'starts_on' => '2027-02-01', 'ends_on' => '2027-01-01',
        ]))->assertUnprocessable()->assertJsonValidationErrors('ends_on');
        $this->actingAs($manager)->withHeaders($headers)->postJson('/api/admin/gradebook/periods', $this->payload())->assertUnprocessable()->assertJsonValidationErrors('name');
    }

    public function test_delegated_permission_can_manage_periods_but_tenant_scope_and_role_checks_are_enforced(): void
    {
        $organization = $this->organization('Tenant A');
        $otherOrganization = $this->organization('Tenant B');
        $staff = $this->user('Delegated staff');
        $this->membership($organization, $staff, 'staff', ['grades.manage' => true]);
        $headers = ['X-Organization-ID' => $organization->id, 'X-Organization-Role' => 'staff'];
        $created = $this->actingAs($staff)->withHeaders($headers)->postJson('/api/admin/gradebook/periods', $this->payload())->assertCreated();
        $id = $created->json('period.id');

        $otherHeaders = ['X-Organization-ID' => $otherOrganization->id, 'X-Organization-Role' => 'school_manager'];
        $otherManager = $this->user('Other manager');
        $this->membership($otherOrganization, $otherManager, 'school_manager');
        $this->actingAs($otherManager)->withHeaders($otherHeaders)->deleteJson('/api/admin/gradebook/periods/'.$id)->assertNotFound();

        $teacher = $this->user('Unprivileged teacher');
        $this->membership($organization, $teacher, 'teacher');
        $teacherHeaders = ['X-Organization-ID' => $organization->id, 'X-Organization-Role' => 'teacher'];
        $this->actingAs($teacher)->withHeaders($teacherHeaders)->postJson('/api/admin/gradebook/periods', $this->payload(['name' => 'No permission']))->assertForbidden();

        $this->assertSame(1, GradeReportPeriod::where('organization_id', $organization->id)->count());
    }
}
