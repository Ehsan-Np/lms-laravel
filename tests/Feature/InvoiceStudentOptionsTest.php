<?php

namespace Tests\Feature;

use App\Models\Organization;
use App\Models\OrganizationMembership;
use App\Models\Student;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

class InvoiceStudentOptionsTest extends TestCase
{
    use RefreshDatabase;

    private function org(string $name): Organization
    {
        return Organization::create(['id' => (string) Str::ulid(), 'name' => $name, 'slug' => Str::slug($name).'-'.Str::lower(Str::random(7)), 'type' => 'school', 'status' => 'active']);
    }

    private function user(string $name): User
    {
        return User::create(['id' => (string) Str::ulid(), 'name' => $name, 'password' => 'long-test-password', 'status' => 'active', 'password_change_required' => false]);
    }

    private function member(Organization $org, User $user, string $role, array $permissions = []): void
    {
        OrganizationMembership::create(['id' => (string) Str::ulid(), 'organization_id' => $org->id, 'user_id' => $user->id, 'role_key' => $role, 'permissions' => $permissions, 'status' => 'active']);
    }

    public function test_finance_manager_can_search_and_page_through_only_active_students_in_the_selected_tenant(): void
    {
        $org = $this->org('Invoice options tenant');
        $foreign = $this->org('Foreign invoice options');
        $manager = $this->user('Finance manager');
        $this->member($org, $manager, 'finance');
        $headers = ['X-Organization-ID' => $org->id, 'X-Organization-Role' => 'finance'];
        $studentIds = [];
        for ($index = 1; $index <= 51; $index++) {
            $student = Student::create(['id' => (string) Str::ulid(), 'organization_id' => $org->id, 'student_number' => sprintf('INV-OPT-%02d', $index), 'first_name' => $index === 51 ? 'UniqueSearch' : 'Student', 'last_name' => 'Learner', 'grade' => 'grade-7', 'registration_status' => 'active']);
            $studentIds[] = $student->id;
        }
        Student::create(['id' => (string) Str::ulid(), 'organization_id' => $org->id, 'student_number' => 'INV-OPT-INACTIVE', 'first_name' => 'Inactive', 'last_name' => 'Learner', 'grade' => 'grade-7', 'registration_status' => 'inactive']);
        Student::create(['id' => (string) Str::ulid(), 'organization_id' => $foreign->id, 'student_number' => 'INV-OPT-FOREIGN', 'first_name' => 'Foreign', 'last_name' => 'Learner', 'grade' => 'grade-7', 'registration_status' => 'active']);

        $this->actingAs($manager)->withHeaders($headers)->getJson('/api/admin/invoice-students')->assertOk()->assertJsonPath('total', 51)->assertJsonPath('last_page', 2)->assertJsonCount(50, 'data')->assertJsonMissing(['student_number' => 'INV-OPT-INACTIVE'])->assertJsonMissing(['student_number' => 'INV-OPT-FOREIGN']);
        $this->actingAs($manager)->withHeaders($headers)->getJson('/api/admin/invoice-students?page=2')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.student_number', 'INV-OPT-51');
        $this->actingAs($manager)->withHeaders($headers)->getJson('/api/admin/invoice-students?q=UniqueSearch')->assertOk()->assertJsonPath('total', 1)->assertJsonPath('data.0.id', $studentIds[50]);
    }

    public function test_invoice_student_picker_requires_finance_management_not_only_read_access(): void
    {
        $org = $this->org('Invoice picker permissions');
        $staff = $this->user('Finance reader');
        $this->member($org, $staff, 'staff', ['finance.view_all' => true]);
        $headers = ['X-Organization-ID' => $org->id, 'X-Organization-Role' => 'staff'];
        $this->actingAs($staff)->withHeaders($headers)->getJson('/api/admin/invoice-students')->assertForbidden();
        $staff->memberships()->where('organization_id', $org->id)->firstOrFail()->update(['permissions' => ['finance.manage' => true]]);
        $this->actingAs($staff)->withHeaders($headers)->getJson('/api/admin/invoice-students')->assertOk()->assertJsonPath('total', 0);
    }
}
