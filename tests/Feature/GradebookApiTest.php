<?php

namespace Tests\Feature;

use App\Models\AuditEvent;
use App\Models\BotConnection;
use App\Models\Classroom;
use App\Models\Family;
use App\Models\FamilyGuardian;
use App\Models\GradeReportSnapshot;
use App\Models\GradeReportSnapshotReview;
use App\Models\Organization;
use App\Models\OrganizationMembership;
use App\Models\Student;
use App\Models\StudentEnrollment;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

class GradebookApiTest extends TestCase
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

    private function classroom(Organization $organization, string $name = '7A'): Classroom
    {
        return Classroom::create(['id' => (string) Str::ulid(), 'organization_id' => $organization->id, 'academic_year' => '1405-1406', 'grade' => 'grade-7', 'field_of_study' => '', 'section_name' => $name, 'status' => 'active']);
    }

    private function student(Organization $organization, Classroom $classroom, string $number): Student
    {
        $student = Student::create(['id' => (string) Str::ulid(), 'organization_id' => $organization->id, 'student_number' => $number, 'first_name' => 'Student', 'last_name' => $number, 'grade' => 'grade-7', 'registration_status' => 'active']);
        StudentEnrollment::create(['id' => (string) Str::ulid(), 'organization_id' => $organization->id, 'student_id' => $student->id, 'classroom_id' => $classroom->id, 'academic_year' => '1405-1406', 'grade' => 'grade-7', 'class_name' => $classroom->section_name, 'status' => 'active', 'starts_on' => '2026-09-01']);

        return $student;
    }

    private function headers(Organization $organization, string $role): array
    {
        return ['X-Organization-ID' => $organization->id, 'X-Organization-Role' => $role];
    }

    private function policyPayload(array $overrides = []): array
    {
        return array_merge([
            'academic_year' => '1405-1406', 'policy_code' => 'grade7-general', 'name' => 'School-approved grading profile',
            'school_level' => 'lower-secondary', 'grade' => 'grade-7', 'academic_track' => 'general', 'subject_type' => 'standard',
            'components' => [
                ['code' => 'written', 'label' => 'Written', 'weight' => 2],
                ['code' => 'oral', 'label' => 'Oral', 'weight' => 1],
            ],
            'score_scale' => 20, 'precision_digits' => 2, 'rounding_increment' => 0.01, 'rounding_mode' => 'half_up', 'passing_threshold' => 10,
            'regulation_reference' => 'School-approved only', 'regulation_version' => '1405-1406-v1', 'regulation_source' => 'Approved internally',
        ], $overrides);
    }

    private function reportPeriod(Organization $organization, User $manager): string
    {
        return $this->actingAs($manager)->withHeaders($this->headers($organization, 'school_manager'))->postJson('/api/admin/gradebook/periods', [
            'academic_year' => '1405-1406', 'name' => 'First term', 'period_type' => 'regular', 'starts_on' => '2026-09-23', 'ends_on' => '2027-01-20',
        ])->assertCreated()->json('period.id');
    }

    private function createAssessment(Organization $organization, User $actor, Classroom $classroom, string $periodId, string $profileId, string $componentCode, string $title, string $role = 'teacher', string $subjectCode = 'MATH'): string
    {
        return $this->actingAs($actor)->withHeaders($this->headers($organization, $role))->postJson('/api/gradebook/assessments', [
            'classroom_id' => $classroom->id, 'report_period_id' => $periodId, 'policy_profile_id' => $profileId,
            'subject_code' => $subjectCode, 'subject_name' => $subjectCode === 'MATH' ? 'Mathematics' : 'Science', 'component_code' => $componentCode,
            'title' => $title, 'maximum_score' => 10,
        ])->assertCreated()->json('assessment.id');
    }

    public function test_teacher_saves_complete_roster_and_only_published_assessments_appear_in_weighted_report(): void
    {
        $organization = $this->organization('Gradebook school');
        $manager = $this->user('Gradebook manager');
        $teacher = $this->user('Assigned gradebook teacher');
        $this->membership($organization, $manager, 'school_manager');
        $this->membership($organization, $teacher, 'teacher');
        $classroom = $this->classroom($organization);
        $classroom->teachers()->attach($teacher->id);
        $this->classroom($organization, '7B');
        $student = $this->student($organization, $classroom, 'GB-1');
        $managerHeaders = $this->headers($organization, 'school_manager');
        $this->actingAs($teacher)->withHeaders($this->headers($organization, 'teacher'))->getJson('/api/gradebook/classrooms')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $classroom->id);
        $periodId = $this->reportPeriod($organization, $manager);
        $profileId = $this->actingAs($manager)->withHeaders($managerHeaders)->postJson('/api/admin/gradebook/policies', $this->policyPayload())
            ->assertCreated()->assertJsonPath('profile.version', 1)->json('profile.id');

        $writtenOne = $this->createAssessment($organization, $teacher, $classroom, $periodId, $profileId, 'written', 'Quiz 1');
        $writtenTwo = $this->createAssessment($organization, $teacher, $classroom, $periodId, $profileId, 'written', 'Quiz 2');
        $oral = $this->createAssessment($organization, $teacher, $classroom, $periodId, $profileId, 'oral', 'Oral exam');
        foreach ([[$writtenOne, 8], [$writtenTwo, 10], [$oral, 9]] as [$assessmentId, $score]) {
            $this->actingAs($teacher)->withHeaders($this->headers($organization, 'teacher'))->putJson("/api/gradebook/assessments/{$assessmentId}/entries", [
                'expected_revision' => 1, 'entries' => [['student_id' => $student->id, 'mark_status' => 'scored', 'score' => $score]],
            ])->assertOk()->assertJsonPath('assessment.revision', 2);
            if ($assessmentId === $writtenOne) {
                $audit = AuditEvent::where('event_key', 'gradebook.entries.saved')->firstOrFail();
                $this->assertEquals(8, $audit->metadata['changes'][0]['after']['score']);
                $this->assertNotEmpty($audit->metadata['changes'][0]['grade_entry_id']);
            }
            $this->actingAs($teacher)->withHeaders($this->headers($organization, 'teacher'))->postJson("/api/gradebook/assessments/{$assessmentId}/submit", [])->assertOk();
            $this->actingAs($manager)->withHeaders($managerHeaders)->postJson("/api/admin/gradebook/assessments/{$assessmentId}/publish", [])->assertOk();
        }

        $this->actingAs($teacher)->withHeaders($this->headers($organization, 'teacher'))->getJson('/api/gradebook/report?'.http_build_query([
            'classroom_id' => $classroom->id, 'report_period_id' => $periodId, 'subject_code' => 'MATH',
        ]))->assertOk()->assertJsonPath('report.rows.0.components.written.score', 18)->assertJsonPath('report.rows.0.components.oral.score', 18)
            ->assertJsonPath('report.rows.0.calculated_score', 18)->assertJsonPath('report.rows.0.pass_status', true);

        $this->actingAs($teacher)->withHeaders($this->headers($organization, 'teacher'))->putJson("/api/gradebook/assessments/{$writtenOne}/entries", [
            'expected_revision' => 1, 'entries' => [['student_id' => $student->id, 'mark_status' => 'scored', 'score' => 5]],
        ])->assertStatus(409);
    }

    public function test_unscored_status_is_not_assumed_zero_and_versions_and_tenant_boundaries_are_enforced(): void
    {
        $organization = $this->organization('Gradebook tenant A');
        $otherOrganization = $this->organization('Gradebook tenant B');
        $manager = $this->user('Gradebook tenant manager');
        $teacher = $this->user('Gradebook tenant teacher');
        $outsider = $this->user('Other tenant teacher');
        $this->membership($organization, $manager, 'school_manager');
        $this->membership($organization, $teacher, 'teacher');
        $this->membership($otherOrganization, $outsider, 'teacher');
        $classroom = $this->classroom($organization);
        $classroom->teachers()->attach($teacher->id);
        $student = $this->student($organization, $classroom, 'GB-2');
        $periodId = $this->reportPeriod($organization, $manager);
        $headers = $this->headers($organization, 'school_manager');
        $first = $this->actingAs($manager)->withHeaders($headers)->postJson('/api/admin/gradebook/policies', $this->policyPayload())->assertCreated()->json('profile.id');
        $second = $this->actingAs($manager)->withHeaders($headers)->postJson('/api/admin/gradebook/policies', $this->policyPayload(['name' => 'Approved revision']))->assertCreated()->assertJsonPath('profile.version', 2)->json('profile.id');
        $assessmentId = $this->createAssessment($organization, $teacher, $classroom, $periodId, $second, 'written', 'Unscored');
        $this->actingAs($teacher)->withHeaders($this->headers($organization, 'teacher'))->putJson("/api/gradebook/assessments/{$assessmentId}/entries", [
            'expected_revision' => 1, 'entries' => [['student_id' => $student->id, 'mark_status' => 'absent', 'score' => null]],
        ])->assertOk();
        $this->actingAs($teacher)->withHeaders($this->headers($organization, 'teacher'))->postJson("/api/gradebook/assessments/{$assessmentId}/submit", [])->assertOk();
        $this->actingAs($manager)->withHeaders($headers)->postJson("/api/admin/gradebook/assessments/{$assessmentId}/publish", [])->assertOk();
        $this->actingAs($teacher)->withHeaders($this->headers($organization, 'teacher'))->getJson('/api/gradebook/report?'.http_build_query([
            'classroom_id' => $classroom->id, 'report_period_id' => $periodId, 'subject_code' => 'MATH',
        ]))->assertOk()->assertJsonPath('report.rows.0.calculated_score', null)->assertJsonPath('report.rows.0.missing_components.0', 'written');
        $this->actingAs($manager)->withHeaders($headers)->postJson('/api/admin/gradebook/reports/publish', [
            'classroom_id' => $classroom->id, 'report_period_id' => $periodId, 'subject_code' => 'MATH',
        ])->assertUnprocessable();
        $this->assertDatabaseHas('grading_policy_profiles', ['id' => $first, 'status' => 'retired']);

        $this->actingAs($outsider)->withHeaders($this->headers($otherOrganization, 'teacher'))->getJson("/api/gradebook/assessments/{$assessmentId}/entries")->assertNotFound();
        $this->actingAs($outsider)->withHeaders($this->headers($otherOrganization, 'teacher'))->postJson('/api/admin/gradebook/policies', $this->policyPayload())->assertForbidden();
    }

    public function test_rounding_modes_are_applied_to_configured_increments(): void
    {
        $organization = $this->organization('Rounding school');
        $manager = $this->user('Rounding manager');
        $teacher = $this->user('Rounding teacher');
        $this->membership($organization, $manager, 'school_manager');
        $this->membership($organization, $teacher, 'teacher');
        $classroom = $this->classroom($organization);
        $classroom->teachers()->attach($teacher->id);
        $student = $this->student($organization, $classroom, 'GB-ROUND');
        $periodId = $this->reportPeriod($organization, $manager);
        $base = $this->policyPayload([
            'components' => [['code' => 'final', 'label' => 'Final', 'weight' => 1]],
            'score_scale' => 10, 'precision_digits' => 1, 'rounding_increment' => 0.5, 'passing_threshold' => null,
        ]);
        $managerHeaders = $this->headers($organization, 'school_manager');
        $teacherHeaders = $this->headers($organization, 'teacher');

        foreach ([['half-up', 'half_up', 'MATH', 2.5], ['half-down', 'half_down', 'SCI', 2.0]] as [$suffix, $mode, $subjectCode, $expected]) {
            $profileId = $this->actingAs($manager)->withHeaders($managerHeaders)->postJson('/api/admin/gradebook/policies', array_merge($base, [
                'policy_code' => 'round-'.$suffix, 'name' => 'Rounding '.$suffix, 'rounding_mode' => $mode,
            ]))->assertCreated()->json('profile.id');
            $assessmentId = $this->createAssessment($organization, $teacher, $classroom, $periodId, $profileId, 'final', 'Rounding case', 'teacher', $subjectCode);
            $this->actingAs($teacher)->withHeaders($teacherHeaders)->putJson("/api/gradebook/assessments/{$assessmentId}/entries", [
                'expected_revision' => 1, 'entries' => [['student_id' => $student->id, 'mark_status' => 'scored', 'score' => 2.25]],
            ])->assertOk();
            $this->actingAs($teacher)->withHeaders($teacherHeaders)->postJson("/api/gradebook/assessments/{$assessmentId}/submit", [])->assertOk();
            $this->actingAs($manager)->withHeaders($managerHeaders)->postJson("/api/admin/gradebook/assessments/{$assessmentId}/publish", [])->assertOk();
            $report = $this->actingAs($teacher)->withHeaders($teacherHeaders)->getJson('/api/gradebook/report?'.http_build_query([
                'classroom_id' => $classroom->id, 'report_period_id' => $periodId, 'subject_code' => $subjectCode,
            ]))->assertOk();
            $this->assertEquals($expected, $report->json('report.rows.0.calculated_score'));
        }
    }

    public function test_published_report_snapshots_are_immutable_versioned_and_tenant_scoped(): void
    {
        $organization = $this->organization('Snapshot school');
        $otherOrganization = $this->organization('Snapshot other school');
        $manager = $this->user('Snapshot manager');
        $reviewer = $this->user('Snapshot independent reviewer');
        $teacher = $this->user('Snapshot teacher');
        $outsider = $this->user('Snapshot outsider');
        $studentAccount = $this->user('Snapshot student account');
        $guardian = $this->user('Snapshot guardian');
        $this->membership($organization, $manager, 'school_manager');
        $this->membership($organization, $reviewer, 'school_manager');
        $this->membership($organization, $teacher, 'teacher');
        $this->membership($organization, $studentAccount, 'student');
        $this->membership($organization, $guardian, 'guardian');
        $this->membership($otherOrganization, $outsider, 'teacher');
        $classroom = $this->classroom($organization);
        $classroom->teachers()->attach($teacher->id);
        $family = Family::create(['id' => (string) Str::ulid(), 'organization_id' => $organization->id, 'created_by' => $manager->id, 'title' => 'Snapshot family', 'registration_status' => 'approved']);
        $student = $this->student($organization, $classroom, 'GB-SNAPSHOT');
        $student->update(['family_id' => $family->id, 'user_id' => $studentAccount->id]);
        $secondStudent = $this->student($organization, $classroom, 'GB-SNAPSHOT-2');
        $secondStudent->update(['family_id' => $family->id]);
        FamilyGuardian::create(['id' => (string) Str::ulid(), 'family_id' => $family->id, 'user_id' => $guardian->id, 'name' => 'Snapshot guardian', 'relationship' => 'parent', 'is_primary' => true, 'is_deceased' => false, 'verification_status' => 'otp_verified']);
        BotConnection::create(['id' => (string) Str::ulid(), 'organization_id' => $organization->id, 'user_id' => $guardian->id, 'platform' => 'telegram', 'external_chat_id' => 'snapshot-guardian-chat', 'status' => 'active', 'connected_at' => now()]);
        $periodId = $this->reportPeriod($organization, $manager);
        $managerHeaders = $this->headers($organization, 'school_manager');
        $reviewerHeaders = $this->headers($organization, 'school_manager');
        $teacherHeaders = $this->headers($organization, 'teacher');
        $profileId = $this->actingAs($manager)->withHeaders($managerHeaders)->postJson('/api/admin/gradebook/policies', $this->policyPayload([
            'components' => [['code' => 'final', 'label' => 'Final', 'weight' => 1]],
        ]))->assertCreated()->json('profile.id');
        $assessmentId = $this->createAssessment($organization, $teacher, $classroom, $periodId, $profileId, 'final', 'Final score');
        $entryUrl = "/api/gradebook/assessments/{$assessmentId}/entries";
        $this->actingAs($teacher)->withHeaders($teacherHeaders)->putJson($entryUrl, [
            'expected_revision' => 1, 'entries' => [
                ['student_id' => $student->id, 'mark_status' => 'scored', 'score' => 8],
                ['student_id' => $secondStudent->id, 'mark_status' => 'scored', 'score' => 8],
            ],
        ])->assertOk();
        $this->actingAs($teacher)->withHeaders($teacherHeaders)->postJson("/api/gradebook/assessments/{$assessmentId}/submit", [])->assertOk();
        $this->actingAs($manager)->withHeaders($managerHeaders)->postJson("/api/admin/gradebook/assessments/{$assessmentId}/publish", [])->assertOk();
        $filters = ['classroom_id' => $classroom->id, 'report_period_id' => $periodId, 'subject_code' => 'MATH'];
        $first = $this->actingAs($manager)->withHeaders($managerHeaders)->postJson('/api/admin/gradebook/reports/publish', $filters)
            ->assertCreated()->assertJsonPath('snapshot.version', 1)->assertJsonPath('snapshot.report_payload.rows.0.calculated_score', 16)->json('snapshot.id');
        $reviewUrl = "/api/admin/gradebook/reports/{$first}/review";
        $this->actingAs($studentAccount)->withHeaders($this->headers($organization, 'student'))->getJson('/api/gradebook/my-reports')->assertOk()->assertJsonCount(0, 'data');
        $this->actingAs($studentAccount)->withHeaders($this->headers($organization, 'student'))->get("/api/gradebook/my-reports/{$first}/csv")->assertNotFound();
        $pendingHistory = $this->actingAs($manager)->withHeaders($managerHeaders)->getJson('/api/gradebook/reports?'.http_build_query($filters))->assertOk();
        $this->assertSame('pending', $pendingHistory->json('data.0.review_status'));
        $this->assertFalse($pendingHistory->json('data.0.can_review'));
        $reviewerHistory = $this->actingAs($reviewer)->withHeaders($reviewerHeaders)->getJson('/api/gradebook/reports?'.http_build_query($filters))->assertOk();
        $this->assertTrue($reviewerHistory->json('data.0.can_review'));
        $this->actingAs($manager)->withHeaders($managerHeaders)->postJson($reviewUrl, ['decision' => 'approved'])->assertForbidden();
        $this->actingAs($teacher)->withHeaders($teacherHeaders)->postJson($reviewUrl, ['decision' => 'approved'])->assertForbidden();
        $this->actingAs($reviewer)->withHeaders($reviewerHeaders)->postJson($reviewUrl, ['decision' => 'approved', 'reason' => 'Independent check passed'])->assertOk()->assertJsonPath('review.decision', 'approved');
        $reviewRecord = GradeReportSnapshotReview::where('snapshot_id', $first)->firstOrFail();
        try {
            $reviewRecord->update(['decision' => 'rejected']);
            $this->fail('A finalized review decision must be immutable.');
        } catch (\LogicException $exception) {
            $this->assertStringContainsString('immutable', $exception->getMessage());
        }
        $this->assertDatabaseHas('audit_events', ['event_key' => 'gradebook.report.reviewed', 'subject_id' => $reviewRecord->id]);

        $this->actingAs($reviewer)->withHeaders($reviewerHeaders)->postJson($reviewUrl, ['decision' => 'rejected', 'reason' => 'Second review is disallowed'])->assertStatus(409);
        $this->actingAs($manager)->withHeaders($managerHeaders)->postJson('/api/admin/gradebook/reports/publish', $filters)->assertStatus(409);
        $firstSnapshot = GradeReportSnapshot::findOrFail($first);
        try {
            $firstSnapshot->update(['status' => 'recalled']);
            $this->fail('A published report snapshot must not be editable.');
        } catch (\LogicException $exception) {
            $this->assertStringContainsString('immutable', $exception->getMessage());
        }

        $this->actingAs($manager)->withHeaders($managerHeaders)->postJson("/api/admin/gradebook/assessments/{$assessmentId}/reopen", ['reason' => 'Correction approved'])->assertOk();
        $this->actingAs($teacher)->withHeaders($teacherHeaders)->putJson($entryUrl, [
            'expected_revision' => 3, 'entries' => [
                ['student_id' => $student->id, 'mark_status' => 'scored', 'score' => 9],
                ['student_id' => $secondStudent->id, 'mark_status' => 'scored', 'score' => 9],
            ],
        ])->assertOk();
        $this->actingAs($teacher)->withHeaders($teacherHeaders)->postJson("/api/gradebook/assessments/{$assessmentId}/submit", [])->assertOk();
        $this->actingAs($manager)->withHeaders($managerHeaders)->postJson("/api/admin/gradebook/assessments/{$assessmentId}/publish", [])->assertOk();
        $second = $this->actingAs($manager)->withHeaders($managerHeaders)->postJson('/api/admin/gradebook/reports/publish', $filters)
            ->assertCreated()->assertJsonPath('snapshot.version', 2)->assertJsonPath('snapshot.report_payload.rows.0.calculated_score', 18)->json('snapshot.id');
        $this->actingAs($reviewer)->withHeaders($reviewerHeaders)->postJson("/api/admin/gradebook/reports/{$second}/review", ['decision' => 'approved'])->assertOk();

        $this->actingAs($manager)->withHeaders($managerHeaders)->postJson("/api/admin/gradebook/assessments/{$assessmentId}/reopen", ['reason' => 'Third version review'])->assertOk();
        $this->actingAs($teacher)->withHeaders($teacherHeaders)->putJson($entryUrl, [
            'expected_revision' => 5, 'entries' => [
                ['student_id' => $student->id, 'mark_status' => 'scored', 'score' => 10],
                ['student_id' => $secondStudent->id, 'mark_status' => 'scored', 'score' => 10],
            ],
        ])->assertOk();
        $this->actingAs($teacher)->withHeaders($teacherHeaders)->postJson("/api/gradebook/assessments/{$assessmentId}/submit", [])->assertOk();
        $this->actingAs($manager)->withHeaders($managerHeaders)->postJson("/api/admin/gradebook/assessments/{$assessmentId}/publish", [])->assertOk();
        $third = $this->actingAs($manager)->withHeaders($managerHeaders)->postJson('/api/admin/gradebook/reports/publish', $filters)
            ->assertCreated()->assertJsonPath('snapshot.version', 3)->json('snapshot.id');
        $this->actingAs($reviewer)->withHeaders($reviewerHeaders)->postJson("/api/admin/gradebook/reports/{$third}/review", ['decision' => 'rejected', 'reason' => 'The subject value requires correction'])->assertOk();

        $this->assertSame(16.0, (float) GradeReportSnapshot::findOrFail($first)->report_payload['rows'][0]['calculated_score']);
        $this->actingAs($teacher)->withHeaders($teacherHeaders)->getJson('/api/gradebook/reports?'.http_build_query($filters))->assertOk()->assertJsonCount(3, 'data');
        $this->actingAs($teacher)->withHeaders($teacherHeaders)->getJson("/api/gradebook/reports/{$second}")->assertOk()->assertJsonPath('snapshot.version', 2)->assertJsonPath('snapshot.report.rows.0.calculated_score', 18);
        $this->actingAs($outsider)->withHeaders($this->headers($otherOrganization, 'teacher'))->getJson("/api/gradebook/reports/{$second}")->assertNotFound();
        $studentReports = $this->actingAs($studentAccount)->withHeaders($this->headers($organization, 'student'))->getJson('/api/gradebook/my-reports')
            ->assertOk()->assertJsonCount(2, 'data');
        $this->assertCount(1, $studentReports->json('data.0.report.rows'));
        $this->assertSame($student->id, $studentReports->json('data.0.report.rows.0.student_id'));
        $visibleStudentSnapshotIds = collect($studentReports->json('data'))->pluck('id')->all();
        $this->assertNotContains($third, $visibleStudentSnapshotIds);
        $this->actingAs($studentAccount)->withHeaders($this->headers($organization, 'student'))->get("/api/gradebook/my-reports/{$third}/csv")->assertNotFound();
        $studentCsv = $this->actingAs($studentAccount)->withHeaders($this->headers($organization, 'student'))->get("/api/gradebook/my-reports/{$first}/csv");
        $studentCsv->assertOk()->assertHeader('content-type', 'text/csv; charset=UTF-8');
        $studentCsvContent = $studentCsv->streamedContent();
        $this->assertStringContainsString('GB-SNAPSHOT', $studentCsvContent);
        $this->assertStringNotContainsString('GB-SNAPSHOT-2', $studentCsvContent);
        $adminCsv = $this->actingAs($manager)->withHeaders($managerHeaders)->get("/api/gradebook/reports/{$first}/csv");
        $adminCsv->assertOk();
        $this->assertStringContainsString('GB-SNAPSHOT-2', $adminCsv->streamedContent());
        $this->assertSame(2, AuditEvent::where('event_key', 'gradebook.report.exported_csv')->count());
        $this->actingAs($outsider)->withHeaders($this->headers($otherOrganization, 'teacher'))->get("/api/gradebook/reports/{$first}/csv")->assertNotFound();
        $this->actingAs($teacher)->withHeaders($teacherHeaders)->get("/api/gradebook/my-reports/{$first}/csv")->assertForbidden();
        $guardianReports = $this->actingAs($guardian)->withHeaders($this->headers($organization, 'guardian'))->getJson('/api/gradebook/my-reports')
            ->assertOk()->assertJsonCount(2, 'data');
        $this->assertCount(2, $guardianReports->json('data.0.report.rows'));
        $this->actingAs($teacher)->withHeaders($teacherHeaders)->getJson('/api/gradebook/my-reports')->assertForbidden();
    }

    public function test_grade_entry_save_rejects_stale_revision_incomplete_roster_and_scores_above_maximum(): void
    {
        $organization = $this->organization('Gradebook validation');
        $manager = $this->user('Gradebook validation manager');
        $teacher = $this->user('Gradebook validation teacher');
        $this->membership($organization, $manager, 'school_manager');
        $this->membership($organization, $teacher, 'teacher');
        $classroom = $this->classroom($organization);
        $classroom->teachers()->attach($teacher->id);
        $one = $this->student($organization, $classroom, 'GB-3');
        $two = $this->student($organization, $classroom, 'GB-4');
        $periodId = $this->reportPeriod($organization, $manager);
        $profileId = $this->actingAs($manager)->withHeaders($this->headers($organization, 'school_manager'))->postJson('/api/admin/gradebook/policies', $this->policyPayload())->assertCreated()->json('profile.id');
        $assessmentId = $this->createAssessment($organization, $teacher, $classroom, $periodId, $profileId, 'written', 'Roster validation');
        $url = "/api/gradebook/assessments/{$assessmentId}/entries";
        $teacherHeaders = $this->headers($organization, 'teacher');
        $this->actingAs($teacher)->withHeaders($teacherHeaders)->putJson($url, ['expected_revision' => 1, 'entries' => [
            ['student_id' => $one->id, 'mark_status' => 'scored', 'score' => 8],
        ]])->assertUnprocessable();
        $this->actingAs($teacher)->withHeaders($teacherHeaders)->putJson($url, ['expected_revision' => 1, 'entries' => [
            ['student_id' => $one->id, 'mark_status' => 'scored', 'score' => 11], ['student_id' => $two->id, 'mark_status' => 'scored', 'score' => 8],
        ]])->assertStatus(422);
        $this->actingAs($teacher)->withHeaders($teacherHeaders)->putJson($url, ['expected_revision' => 1, 'entries' => [
            ['student_id' => $one->id, 'mark_status' => 'scored', 'score' => 8], ['student_id' => $two->id, 'mark_status' => 'scored', 'score' => 8],
        ]])->assertOk();
        $this->actingAs($teacher)->withHeaders($teacherHeaders)->putJson($url, ['expected_revision' => 1, 'entries' => [
            ['student_id' => $one->id, 'mark_status' => 'scored', 'score' => 9], ['student_id' => $two->id, 'mark_status' => 'scored', 'score' => 9],
        ]])->assertStatus(409);
    }
}
