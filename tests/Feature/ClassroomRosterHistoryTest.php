<?php

namespace Tests\Feature;

use App\Models\Classroom;
use App\Models\Organization;
use App\Models\OrganizationMembership;
use App\Models\Student;
use App\Models\StudentEnrollment;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

class ClassroomRosterHistoryTest extends TestCase
{
    use RefreshDatabase;

    public function test_assigning_a_student_to_a_new_class_preserves_prior_academic_year_enrollment_history(): void
    {
        $organization = Organization::create(['id' => (string) Str::ulid(), 'name' => 'Roster history school', 'slug' => 'roster-history-'.Str::lower(Str::random(7)), 'type' => 'school', 'status' => 'active']);
        $manager = User::create(['id' => (string) Str::ulid(), 'name' => 'Roster manager', 'password' => 'long-test-password', 'status' => 'active', 'password_change_required' => false]);
        OrganizationMembership::create(['id' => (string) Str::ulid(), 'organization_id' => $organization->id, 'user_id' => $manager->id, 'role_key' => 'school_manager', 'permissions' => [], 'status' => 'active']);
        $student = Student::create(['id' => (string) Str::ulid(), 'organization_id' => $organization->id, 'student_number' => 'ROSTER-HISTORY-1', 'first_name' => 'Student', 'last_name' => 'Learner', 'grade' => 'grade-7', 'registration_status' => 'active']);
        $previousClass = Classroom::create(['id' => (string) Str::ulid(), 'organization_id' => $organization->id, 'academic_year' => '1404-1405', 'grade' => 'grade-7', 'field_of_study' => '', 'section_name' => 'Prior class', 'status' => 'active']);
        $currentClass = Classroom::create(['id' => (string) Str::ulid(), 'organization_id' => $organization->id, 'academic_year' => '1405-1406', 'grade' => 'grade-7', 'field_of_study' => '', 'section_name' => 'Old current class', 'status' => 'active']);
        $previousEnrollment = StudentEnrollment::create(['id' => (string) Str::ulid(), 'organization_id' => $organization->id, 'student_id' => $student->id, 'classroom_id' => $previousClass->id, 'academic_year' => '1404-1405', 'grade' => 'grade-7', 'class_name' => 'Prior class', 'status' => 'active', 'starts_on' => '2025-09-01']);
        $currentEnrollment = StudentEnrollment::create(['id' => (string) Str::ulid(), 'organization_id' => $organization->id, 'student_id' => $student->id, 'classroom_id' => $currentClass->id, 'academic_year' => '1405-1406', 'grade' => 'grade-7', 'class_name' => 'Old current class', 'status' => 'active', 'starts_on' => '2026-09-01']);
        $headers = ['X-Organization-ID' => $organization->id, 'X-Organization-Role' => 'school_manager'];

        $response = $this->actingAs($manager)->withHeaders($headers)->postJson('/api/admin/classrooms', ['academic_year' => '1405-1406', 'grade' => 'grade-7', 'field_of_study' => '', 'section_name' => 'New current class', 'teacher_ids' => [], 'student_ids' => [$student->id]])->assertCreated();
        $newClassId = $response->json('classroom.id');

        $this->assertDatabaseHas('student_enrollments', ['id' => $previousEnrollment->id, 'status' => 'active', 'classroom_id' => $previousClass->id]);
        $this->assertDatabaseHas('student_enrollments', ['id' => $currentEnrollment->id, 'status' => 'inactive', 'classroom_id' => $currentClass->id]);
        $this->assertDatabaseHas('student_enrollments', ['organization_id' => $organization->id, 'student_id' => $student->id, 'classroom_id' => $newClassId, 'academic_year' => '1405-1406', 'status' => 'active']);
    }
}
