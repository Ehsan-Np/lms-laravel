<?php

namespace Tests\Feature;

use App\Models\Organization;
use App\Models\OrganizationMembership;
use App\Models\Student;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

class TransportApiTest extends TestCase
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

    private function student(Organization $organization, User $user, string $number): Student
    {
        return Student::create(['id' => (string) Str::ulid(), 'organization_id' => $organization->id, 'user_id' => $user->id, 'student_number' => $number, 'first_name' => 'Route', 'last_name' => $number, 'grade' => 'grade-6', 'registration_status' => 'active']);
    }

    public function test_manager_creates_capacity_limited_route_and_assigned_driver_records_daily_roster(): void
    {
        $organization = $this->organization('Transport workflow school');
        $manager = $this->user('Transport manager');
        $driver = $this->user('Assigned driver');
        $studentAccount = $this->user('Transport student');
        $this->membership($organization, $manager, 'school_manager');
        $this->membership($organization, $driver, 'staff');
        $this->membership($organization, $studentAccount, 'student');
        $student = $this->student($organization, $studentAccount, 'TR-1');
        $managerHeaders = ['X-Organization-ID' => $organization->id, 'X-Organization-Role' => 'school_manager'];
        $driverHeaders = ['X-Organization-ID' => $organization->id, 'X-Organization-Role' => 'staff'];

        $vehicle = $this->actingAs($manager)->withHeaders($managerHeaders)->postJson('/api/admin/transport/vehicles', ['label' => 'Mini bus', 'registration_number' => 'T-100', 'capacity' => 1])->assertCreated()->json('vehicle');
        $route = $this->actingAs($manager)->withHeaders($managerHeaders)->postJson('/api/admin/transport/routes', [
            'route_name' => 'North route', 'direction' => 'to_school', 'vehicle_id' => $vehicle['id'], 'driver_user_id' => $driver->id,
            'stops' => [['stop_name' => 'Park', 'sequence' => 1, 'planned_time' => '07:10'], ['stop_name' => 'Library square', 'sequence' => 2, 'planned_time' => '07:25']],
        ])->assertCreated()->assertJsonPath('route.stops.1.stop_name', 'Library square')->json('route');
        $assignment = $this->actingAs($manager)->withHeaders($managerHeaders)->postJson('/api/admin/transport/assignments', [
            'route_id' => $route['id'], 'stop_id' => $route['stops'][0]['id'], 'student_id' => $student->id, 'starts_on' => today()->toDateString(), 'ends_on' => today()->toDateString(),
        ])->assertCreated()->json('assignment');

        $anotherAccount = $this->user('Second transport student');
        $this->membership($organization, $anotherAccount, 'student');
        $anotherStudent = $this->student($organization, $anotherAccount, 'TR-2');
        $this->actingAs($manager)->withHeaders($managerHeaders)->postJson('/api/admin/transport/assignments', [
            'route_id' => $route['id'], 'stop_id' => $route['stops'][1]['id'], 'student_id' => $anotherStudent->id,
        ])->assertUnprocessable();
        $this->actingAs($manager)->withHeaders($managerHeaders)->postJson('/api/admin/transport/assignments', [
            'route_id' => $route['id'], 'stop_id' => $route['stops'][1]['id'], 'student_id' => $anotherStudent->id, 'starts_on' => today()->addDay()->toDateString(),
        ])->assertCreated();
        $this->actingAs($manager)->withHeaders($managerHeaders)->patchJson('/api/admin/transport/routes/'.$route['id'], ['vehicle_id' => null])->assertConflict();
        $this->actingAs($manager)->withHeaders($managerHeaders)->getJson('/api/admin/transport/vehicles')->assertOk()->assertJsonCount(1, 'data');

        $this->actingAs($driver)->withHeaders($driverHeaders)->getJson('/api/admin/transport/routes')->assertOk()->assertJsonPath('data.0.id', $route['id']);
        $serviceDate = today()->toDateString();
        $this->actingAs($driver)->withHeaders($driverHeaders)->getJson('/api/admin/transport/roster?route_id='.$route['id'].'&service_date='.$serviceDate)->assertOk()->assertJsonCount(1, 'data');
        $this->actingAs($driver)->withHeaders($driverHeaders)->putJson('/api/admin/transport/roster/'.$assignment['id'], ['service_date' => $serviceDate, 'status' => 'boarded'])->assertOk()->assertJsonPath('event.status', 'boarded');
        $this->actingAs($driver)->withHeaders($driverHeaders)->putJson('/api/admin/transport/roster/'.$assignment['id'], ['service_date' => $serviceDate, 'status' => 'not_present'])->assertOk()->assertJsonPath('event.status', 'not_present');
        $this->assertDatabaseCount('transport_roster_events', 1);
        $this->assertDatabaseHas('transport_roster_events', ['assignment_id' => $assignment['id'], 'status' => 'not_present']);
        $this->assertDatabaseHas('audit_events', ['organization_id' => $organization->id, 'event_key' => 'transport.roster_recorded']);
    }

    public function test_student_can_only_view_own_assigned_route_and_foreign_ids_are_rejected(): void
    {
        $organization = $this->organization('Transport privacy school');
        $otherOrganization = $this->organization('Foreign transport school');
        $manager = $this->user('Privacy transport manager');
        $studentAccount = $this->user('Privacy transport student');
        $otherStudentAccount = $this->user('Foreign transport student');
        $this->membership($organization, $manager, 'school_manager');
        $this->membership($organization, $studentAccount, 'student');
        $this->membership($otherOrganization, $otherStudentAccount, 'student');
        $student = $this->student($organization, $studentAccount, 'TR-ME');
        $foreignStudent = $this->student($otherOrganization, $otherStudentAccount, 'TR-FOREIGN');
        $managerHeaders = ['X-Organization-ID' => $organization->id, 'X-Organization-Role' => 'school_manager'];
        $vehicle = $this->actingAs($manager)->withHeaders($managerHeaders)->postJson('/api/admin/transport/vehicles', ['label' => 'Van', 'registration_number' => 'T-200', 'capacity' => 8])->assertCreated()->json('vehicle');
        $route = $this->actingAs($manager)->withHeaders($managerHeaders)->postJson('/api/admin/transport/routes', [
            'route_name' => 'South route', 'direction' => 'from_school', 'vehicle_id' => $vehicle['id'], 'stops' => [['stop_name' => 'Gate', 'sequence' => 1]],
        ])->assertCreated()->json('route');
        $assignment = $this->actingAs($manager)->withHeaders($managerHeaders)->postJson('/api/admin/transport/assignments', [
            'route_id' => $route['id'], 'stop_id' => $route['stops'][0]['id'], 'student_id' => $student->id,
        ])->assertCreated()->json('assignment');
        $this->actingAs($manager)->withHeaders($managerHeaders)->postJson('/api/admin/transport/assignments', [
            'route_id' => $route['id'], 'stop_id' => $route['stops'][0]['id'], 'student_id' => $foreignStudent->id,
        ])->assertNotFound();

        $studentHeaders = ['X-Organization-ID' => $organization->id, 'X-Organization-Role' => 'student'];
        $this->actingAs($studentAccount)->withHeaders($studentHeaders)->getJson('/api/transport/mine')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.student.id', $student->id);
        $this->actingAs($studentAccount)->withHeaders($studentHeaders)->getJson('/api/transport/mine?student_id='.$foreignStudent->id)->assertForbidden();
        $this->actingAs($studentAccount)->withHeaders($studentHeaders)->putJson('/api/admin/transport/roster/'.$assignment['id'], ['service_date' => today()->toDateString(), 'status' => 'boarded'])->assertForbidden();
        $this->assertDatabaseCount('transport_assignments', 1);
    }

    public function test_delegated_roster_capability_cannot_manage_routes_or_modify_foreign_assignments(): void
    {
        $organization = $this->organization('Transport roster permission school');
        $operator = $this->user('Roster operator');
        $this->membership($organization, $operator, 'staff', ['transport.roster' => true]);
        $headers = ['X-Organization-ID' => $organization->id, 'X-Organization-Role' => 'staff'];
        $this->actingAs($operator)->withHeaders($headers)->postJson('/api/admin/transport/vehicles', ['label' => 'Nope', 'registration_number' => 'NO-1'])->assertForbidden();
        $this->actingAs($operator)->withHeaders($headers)->postJson('/api/admin/transport/assignments', ['route_id' => (string) Str::ulid(), 'stop_id' => (string) Str::ulid(), 'student_id' => (string) Str::ulid()])->assertForbidden();
        $this->assertDatabaseCount('transport_vehicles', 0);
        $this->assertDatabaseCount('transport_assignments', 0);
    }
}
