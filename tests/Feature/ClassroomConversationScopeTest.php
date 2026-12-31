<?php

namespace Tests\Feature;

use App\Models\Conversation;
use App\Models\Organization;
use App\Models\OrganizationMembership;
use App\Models\Student;
use App\Models\StudentEnrollment;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

class ClassroomConversationScopeTest extends TestCase
{
    use RefreshDatabase;

    private function organization(): Organization
    {
        return Organization::create(['id' => (string) Str::ulid(), 'name' => 'Classroom privacy school', 'slug' => 'classroom-'.Str::lower(Str::random(8)), 'type' => 'school', 'status' => 'active']);
    }

    private function user(string $name): User
    {
        return User::create(['id' => (string) Str::ulid(), 'name' => $name, 'password' => 'long-test-password', 'status' => 'active', 'password_change_required' => false]);
    }

    private function member(Organization $organization, User $user, string $role, array $permissions = []): void
    {
        OrganizationMembership::create(['id' => (string) Str::ulid(), 'organization_id' => $organization->id, 'user_id' => $user->id, 'role_key' => $role, 'permissions' => $permissions, 'status' => 'active']);
    }

    private function student(Organization $organization, User $user, string $number): Student
    {
        return Student::create(['id' => (string) Str::ulid(), 'organization_id' => $organization->id, 'user_id' => $user->id, 'student_number' => $number, 'first_name' => $user->name, 'last_name' => 'Learner', 'grade' => '10', 'registration_status' => 'active']);
    }

    public function test_students_can_message_only_classmates_and_teachers_assigned_to_their_exact_class(): void
    {
        $organization = $this->organization();
        $manager = $this->user('School manager');
        $studentA = $this->user('Student A');
        $studentB = $this->user('Student B');
        $studentOtherSection = $this->user('Student in section B');
        $studentOtherTrack = $this->user('Student in another track');
        $teacherA = $this->user('Teacher for 10-A');
        $teacherB = $this->user('Teacher for 10-B');
        $this->member($organization, $manager, 'school_manager');
        $this->member($organization, $studentA, 'student');
        $this->member($organization, $studentB, 'student');
        $this->member($organization, $studentOtherSection, 'student');
        $this->member($organization, $studentOtherTrack, 'student');
        $this->member($organization, $teacherA, 'teacher', ['comms.create' => true]);
        $this->member($organization, $teacherB, 'teacher', ['comms.create' => true]);
        $recordA = $this->student($organization, $studentA, 'CLASS-A-1');
        $recordB = $this->student($organization, $studentB, 'CLASS-A-2');
        $recordSectionB = $this->student($organization, $studentOtherSection, 'CLASS-B-1');
        $recordTrack = $this->student($organization, $studentOtherTrack, 'MATH-A-1');
        $managerHeaders = ['X-Organization-ID' => $organization->id, 'X-Organization-Role' => 'school_manager'];
        $classA = $this->actingAs($manager)->withHeaders($managerHeaders)->postJson('/api/admin/classrooms', ['academic_year' => '1405-1406', 'grade' => 'دهم', 'field_of_study' => 'تجربی', 'section_name' => 'الف', 'teacher_ids' => [$teacherA->id], 'student_ids' => [$recordA->id, $recordB->id]])->assertCreated()->json('classroom');
        $this->actingAs($manager)->withHeaders($managerHeaders)->postJson('/api/admin/classrooms', ['academic_year' => '1405-1406', 'grade' => 'دهم', 'field_of_study' => 'تجربی', 'section_name' => 'ب', 'teacher_ids' => [$teacherB->id], 'student_ids' => [$recordSectionB->id]])->assertCreated();
        $this->actingAs($manager)->withHeaders($managerHeaders)->postJson('/api/admin/classrooms', ['academic_year' => '1405-1406', 'grade' => 'دهم', 'field_of_study' => 'ریاضی', 'section_name' => 'الف', 'teacher_ids' => [$teacherB->id], 'student_ids' => [$recordTrack->id]])->assertCreated();
        $legacyMixedChat = Conversation::create(['id' => (string) Str::ulid(), 'organization_id' => $organization->id, 'type' => 'group', 'title' => 'Legacy mixed-section chat', 'created_by' => $studentA->id]);
        $legacyMixedChat->members()->attach($studentA->id, ['member_role' => 'owner']);
        $legacyMixedChat->members()->attach($studentOtherSection->id, ['member_role' => 'member']);

        $studentHeaders = ['X-Organization-ID' => $organization->id, 'X-Organization-Role' => 'student'];
        $this->actingAs($studentA)->withHeaders($studentHeaders)->getJson('/api/conversations/'.$legacyMixedChat->id.'/messages')->assertForbidden();
        $this->actingAs($studentA)->withHeaders($studentHeaders)->getJson('/api/conversation-members/eligible')->assertOk()
            ->assertJsonFragment(['id' => $studentB->id])->assertJsonFragment(['id' => $teacherA->id])->assertJsonFragment(['id' => $manager->id])
            ->assertJsonMissing(['id' => $studentOtherSection->id])->assertJsonMissing(['id' => $studentOtherTrack->id])->assertJsonMissing(['id' => $teacherB->id]);

        $created = $this->actingAs($studentA)->withHeaders($studentHeaders)->postJson('/api/conversations', ['type' => 'direct', 'participant_ids' => [$studentB->id]])->assertCreated();
        $conversationId = $created->json('conversation.id');
        $this->actingAs($studentA)->withHeaders($studentHeaders)->postJson('/api/conversations/'.$conversationId.'/messages', ['body' => 'Private class message'])->assertCreated();
        $this->actingAs($studentB)->withHeaders(['X-Organization-ID' => $organization->id, 'X-Organization-Role' => 'student'])->getJson('/api/conversations/'.$conversationId.'/messages')->assertOk()->assertJsonFragment(['body' => 'Private class message']);
        $this->actingAs($studentOtherSection)->withHeaders(['X-Organization-ID' => $organization->id, 'X-Organization-Role' => 'student'])->postJson('/api/conversations', ['type' => 'direct', 'participant_ids' => [$studentA->id]])->assertUnprocessable();
        $this->actingAs($studentA)->withHeaders($studentHeaders)->postJson('/api/conversations', ['type' => 'direct', 'participant_ids' => [$teacherB->id]])->assertUnprocessable();
        $this->actingAs($teacherA)->withHeaders(['X-Organization-ID' => $organization->id, 'X-Organization-Role' => 'teacher'])->postJson('/api/conversations', ['type' => 'direct', 'participant_ids' => [$studentOtherSection->id]])->assertForbidden();
        $this->actingAs($teacherB)->withHeaders(['X-Organization-ID' => $organization->id, 'X-Organization-Role' => 'teacher'])->postJson('/api/conversations', ['type' => 'direct', 'participant_ids' => [$studentOtherSection->id]])->assertCreated();
        $this->actingAs($studentOtherSection)->withHeaders(['X-Organization-ID' => $organization->id, 'X-Organization-Role' => 'student'])->getJson('/api/conversations/'.$conversationId.'/messages')->assertForbidden();
        $teacherChat = $this->actingAs($studentA)->withHeaders($studentHeaders)->postJson('/api/conversations', ['type' => 'direct', 'participant_ids' => [$teacherA->id]])->assertCreated()->json('conversation.id');
        $this->actingAs($studentA)->withHeaders($studentHeaders)->postJson('/api/conversations/'.$teacherChat.'/messages', ['body' => 'Question for class teacher'])->assertCreated();
        $this->actingAs($teacherA)->withHeaders(['X-Organization-ID' => $organization->id, 'X-Organization-Role' => 'teacher'])->getJson('/api/conversations/'.$teacherChat.'/messages')->assertOk();
        $this->actingAs($manager)->withHeaders($managerHeaders)->putJson('/api/admin/classrooms/'.$classA['id'], ['academic_year' => '1405-1406', 'grade' => 'دهم', 'field_of_study' => 'تجربی', 'section_name' => 'الف', 'teacher_ids' => [], 'student_ids' => [$recordA->id, $recordB->id]])->assertOk();
        $this->actingAs($teacherA)->withHeaders(['X-Organization-ID' => $organization->id, 'X-Organization-Role' => 'teacher'])->getJson('/api/conversations/'.$teacherChat.'/messages')->assertForbidden();
        $this->actingAs($studentA)->withHeaders($studentHeaders)->getJson('/api/admin/classrooms')->assertForbidden();

        $this->assertDatabaseHas('student_enrollments', ['organization_id' => $organization->id, 'student_id' => $recordA->id, 'classroom_id' => $classA['id'], 'status' => 'active']);
        $this->assertDatabaseMissing('classroom_teachers', ['classroom_id' => $classA['id'], 'user_id' => $teacherA->id]);
    }

    public function test_classroom_rosters_and_sync_ignore_foreign_students_linked_by_enrollment_rows(): void
    {
        $organization = $this->organization();
        $foreignOrganization = $this->organization();
        $manager = $this->user('Classroom manager');
        $foreignUser = $this->user('Foreign student');
        $this->member($organization, $manager, 'school_manager');
        $foreignStudent = Student::create(['id' => (string) Str::ulid(), 'organization_id' => $foreignOrganization->id, 'user_id' => $foreignUser->id, 'student_number' => 'FOREIGN-CLASS-1', 'first_name' => 'Private', 'last_name' => 'Student', 'grade' => 'foreign-grade', 'registration_status' => 'active']);
        $headers = ['X-Organization-ID' => $organization->id, 'X-Organization-Role' => 'school_manager'];
        $classroom = $this->actingAs($manager)->withHeaders($headers)->postJson('/api/admin/classrooms', ['academic_year' => '1405-1406', 'grade' => '10', 'field_of_study' => 'science', 'section_name' => 'A', 'teacher_ids' => [], 'student_ids' => []])->assertCreated()->json('classroom');
        $enrollment = StudentEnrollment::create(['id' => (string) Str::ulid(), 'organization_id' => $organization->id, 'student_id' => $foreignStudent->id, 'classroom_id' => $classroom['id'], 'academic_year' => '1405-1406', 'grade' => '10', 'class_name' => 'A', 'status' => 'active', 'starts_on' => today()]);
        $this->actingAs($manager)->withHeaders($headers)->getJson('/api/admin/classrooms')->assertOk()->assertJsonPath('data.0.student_count', 0)->assertJsonMissing(['student_number' => 'FOREIGN-CLASS-1'])->assertJsonMissing(['name' => 'Private Student']);
        $this->actingAs($manager)->withHeaders($headers)->putJson('/api/admin/classrooms/'.$classroom['id'], ['academic_year' => '1405-1406', 'grade' => '10', 'field_of_study' => 'science', 'section_name' => 'A', 'teacher_ids' => [], 'student_ids' => []])->assertOk();
        $this->assertDatabaseHas('student_enrollments', ['id' => $enrollment->id, 'organization_id' => $organization->id, 'student_id' => $foreignStudent->id, 'status' => 'active']);
        $this->assertDatabaseHas('students', ['id' => $foreignStudent->id, 'organization_id' => $foreignOrganization->id, 'grade' => 'foreign-grade', 'registration_status' => 'active']);
    }

    public function test_a_student_moved_to_another_class_loses_old_class_peer_and_teacher_options(): void
    {
        $organization = $this->organization();
        $manager = $this->user('School manager');
        $studentA = $this->user('Student A');
        $studentB = $this->user('Student B');
        $teacherA = $this->user('Teacher A');
        $teacherB = $this->user('Teacher B');
        foreach ([[$manager, 'school_manager'], [$studentA, 'student'], [$studentB, 'student'], [$teacherA, 'teacher'], [$teacherB, 'teacher']] as [$user,$role]) {
            $this->member($organization, $user, $role);
        }
        $recordA = $this->student($organization, $studentA, 'MOVE-1');
        $recordB = $this->student($organization, $studentB, 'MOVE-2');
        $managerHeaders = ['X-Organization-ID' => $organization->id, 'X-Organization-Role' => 'school_manager'];
        $classA = $this->actingAs($manager)->withHeaders($managerHeaders)->postJson('/api/admin/classrooms', ['academic_year' => '1405-1406', 'grade' => 'دهم', 'field_of_study' => 'تجربی', 'section_name' => 'الف', 'teacher_ids' => [$teacherA->id], 'student_ids' => [$recordA->id, $recordB->id]])->assertCreated()->json('classroom');
        $studentHeaders = ['X-Organization-ID' => $organization->id, 'X-Organization-Role' => 'student'];
        $oldChat = $this->actingAs($studentA)->withHeaders($studentHeaders)->postJson('/api/conversations', ['type' => 'direct', 'participant_ids' => [$studentB->id]])->assertCreated()->json('conversation.id');
        $classB = $this->actingAs($manager)->withHeaders($managerHeaders)->postJson('/api/admin/classrooms', ['academic_year' => '1405-1406', 'grade' => 'دهم', 'field_of_study' => 'تجربی', 'section_name' => 'ب', 'teacher_ids' => [$teacherB->id], 'student_ids' => [$recordB->id]])->assertCreated()->json('classroom');
        $this->assertDatabaseHas('student_enrollments', ['student_id' => $recordB->id, 'classroom_id' => $classA['id'], 'status' => 'inactive']);
        $this->assertDatabaseHas('student_enrollments', ['student_id' => $recordB->id, 'classroom_id' => $classB['id'], 'status' => 'active']);
        $this->actingAs($studentB)->withHeaders($studentHeaders)->getJson('/api/conversations/'.$oldChat.'/messages')->assertForbidden();
        $this->actingAs($studentA)->withHeaders($studentHeaders)->getJson('/api/conversation-members/eligible')->assertOk()->assertJsonMissing(['id' => $studentB->id])->assertJsonMissing(['id' => $teacherB->id])->assertJsonFragment(['id' => $teacherA->id]);
    }
}
