<?php

namespace Tests\Feature;

use App\Models\Organization;
use App\Models\OrganizationMembership;
use App\Models\Student;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Deny matrix for student profile and sensitive-profile routes. Denied actors
 * must receive no profile data and must not change or erase the sensitive record.
 */
class StudentSensitiveDenyMatrixTest extends TestCase
{
    use RefreshDatabase;

    private Organization $orgA;
    private Organization $orgB;
    private Student $student;
    private User $unrelatedStudent;
    private User $teacherA;
    private User $managerA;
    private User $managerB;

    protected function setUp(): void
    {
        parent::setUp();

        $this->orgA = $this->organization('Student matrix A');
        $this->orgB = $this->organization('Student matrix B');

        $this->student = Student::create([
            'id' => (string) Str::ulid(), 'organization_id' => $this->orgA->id, 'student_number' => 'SMX-A-1',
            'first_name' => 'Secret', 'last_name' => 'Pupil', 'registration_status' => 'active', 'approved_at' => now(),
            'health_profile' => ['conditions' => [['name' => 'SENSITIVE-ASTHMA', 'severity' => 'high', 'notes' => 'x']]],
            'insurance_profile' => ['basic' => ['status' => 'insured']],
            'support_profile' => ['agency' => 'Support agency'],
        ]);

        $this->unrelatedStudent = $this->user('Unrelated student');
        $this->membership($this->orgA, $this->unrelatedStudent, 'student');
        $this->teacherA = $this->user('Teacher A');
        $this->membership($this->orgA, $this->teacherA, 'teacher');
        $this->managerA = $this->user('Manager A');
        $this->membership($this->orgA, $this->managerA, 'school_manager');
        $this->managerB = $this->user('Manager B');
        $this->membership($this->orgB, $this->managerB, 'school_manager');
    }

    public function test_student_routes_require_authentication(): void
    {
        $this->getJson('/api/students/'.$this->student->id)->assertUnauthorized();
        $this->getJson('/api/admin/students/'.$this->student->id.'/sensitive-profile')->assertUnauthorized();
        $this->putJson('/api/admin/students/'.$this->student->id.'/sensitive-profile', [])->assertUnauthorized();
        $this->deleteJson('/api/admin/students/'.$this->student->id.'/sensitive-profile')->assertUnauthorized();
    }

    public function test_unrelated_student_cannot_read_profile_or_sensitive_data_or_erase_it(): void
    {
        $headers = ['X-Organization-ID' => $this->orgA->id, 'X-Organization-Role' => 'student'];

        $profile = $this->actingAs($this->unrelatedStudent)->withHeaders($headers)->getJson('/api/students/'.$this->student->id);
        $profile->assertForbidden();
        $this->assertStringNotContainsString('Secret', $profile->getContent());

        $this->actingAs($this->unrelatedStudent)->withHeaders($headers)->getJson('/api/admin/students/'.$this->student->id.'/sensitive-profile')->assertForbidden();
        $this->actingAs($this->unrelatedStudent)->withHeaders($headers)->deleteJson('/api/admin/students/'.$this->student->id.'/sensitive-profile')->assertForbidden();

        $this->assertNotNull($this->student->fresh()->health_profile);
    }

    public function test_teacher_without_sensitive_permission_cannot_read_review_or_erase(): void
    {
        $headers = ['X-Organization-ID' => $this->orgA->id, 'X-Organization-Role' => 'teacher'];

        $read = $this->actingAs($this->teacherA)->withHeaders($headers)->getJson('/api/admin/students/'.$this->student->id.'/sensitive-profile');
        $read->assertForbidden();
        $this->assertStringNotContainsString('SENSITIVE-ASTHMA', $read->getContent());

        $this->actingAs($this->teacherA)->withHeaders($headers)->putJson('/api/admin/students/'.$this->student->id.'/sensitive-profile', ['health_profile' => ['conditions' => []]])->assertForbidden();
        $this->actingAs($this->teacherA)->withHeaders($headers)->deleteJson('/api/admin/students/'.$this->student->id.'/sensitive-profile')->assertForbidden();

        $this->assertSame('SENSITIVE-ASTHMA', $this->student->fresh()->health_profile['conditions'][0]['name']);
    }

    public function test_manager_of_another_tenant_gets_not_found_and_cannot_change_the_record(): void
    {
        $headers = ['X-Organization-ID' => $this->orgB->id, 'X-Organization-Role' => 'school_manager'];

        $this->actingAs($this->managerB)->withHeaders($headers)->getJson('/api/students/'.$this->student->id)->assertNotFound();
        $this->actingAs($this->managerB)->withHeaders($headers)->getJson('/api/admin/students/'.$this->student->id.'/sensitive-profile')->assertNotFound();
        $this->actingAs($this->managerB)->withHeaders($headers)->deleteJson('/api/admin/students/'.$this->student->id.'/sensitive-profile', ['reason' => 'cross tenant erase attempt', 'confirmation' => 'DELETE'])->assertNotFound();

        $this->assertNotNull($this->student->fresh()->health_profile);
    }

    public function test_same_tenant_manager_still_has_access_so_the_denials_are_not_a_blanket_block(): void
    {
        $headers = ['X-Organization-ID' => $this->orgA->id, 'X-Organization-Role' => 'school_manager'];

        $this->actingAs($this->managerA)->withHeaders($headers)->getJson('/api/students/'.$this->student->id)->assertOk();
        $this->actingAs($this->managerA)->withHeaders($headers)->getJson('/api/admin/students/'.$this->student->id.'/sensitive-profile')->assertOk();
    }

    private function organization(string $name): Organization
    {
        return Organization::create(['id' => (string) Str::ulid(), 'name' => $name, 'slug' => Str::slug($name).'-'.Str::lower(Str::random(6)), 'type' => 'school', 'status' => 'active']);
    }

    private function user(string $name): User
    {
        return User::create(['id' => (string) Str::ulid(), 'name' => $name, 'password' => 'long-test-password', 'status' => 'active', 'password_change_required' => false]);
    }

    private function membership(Organization $org, User $user, string $role): void
    {
        OrganizationMembership::create(['id' => (string) Str::ulid(), 'organization_id' => $org->id, 'user_id' => $user->id, 'role_key' => $role, 'permissions' => [], 'status' => 'active']);
    }
}
