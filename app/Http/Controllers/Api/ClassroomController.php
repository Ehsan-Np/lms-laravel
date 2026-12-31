<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Classroom;
use App\Models\OrganizationMembership;
use App\Models\RosterChangeBatch;
use App\Models\Student;
use App\Models\StudentEnrollment;
use App\Models\User;
use App\Services\AuditLogger;
use App\Services\ReversibleRosterChanges;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class ClassroomController extends Controller
{
    public function index(Request $request)
    {
        $this->authorizeManagement($request);
        $organization = $request->attributes->get('organization');
        $page = Classroom::where('organization_id', $organization->id)->orderBy('academic_year', 'desc')->orderBy('grade')->orderBy('field_of_study')->orderBy('section_name')->paginate(50);
        $page->getCollection()->transform(fn (Classroom $classroom) => $this->present($classroom));

        return response()->json($page)->header('Cache-Control', 'no-store, private');
    }

    public function options(Request $request)
    {
        $this->authorizeManagement($request);
        $filters = $request->validate(['type' => 'required|in:students,teachers', 'q' => 'sometimes|nullable|string|max:120']);
        $organization = $request->attributes->get('organization');
        $term = trim($filters['q'] ?? '');
        if ($filters['type'] === 'teachers') {
            $ids = $this->activeMemberships($organization->id)->where('role_key', 'teacher')->pluck('user_id');
            $users = User::whereIn('id', $ids)->when($term !== '', fn ($query) => $query->where('name', 'like', '%'.$term.'%'))->orderBy('name')->paginate(50, ['id', 'name']);
            $users->getCollection()->transform(fn ($user) => ['id' => $user->id, 'label' => $user->name, 'role' => 'teacher']);

            return response()->json($users)->header('Cache-Control', 'no-store, private');
        }
        $students = Student::where('organization_id', $organization->id)->where('registration_status', 'active')->when($term !== '', fn ($query) => $query->where(fn ($search) => $search->where('first_name', 'like', '%'.$term.'%')->orWhere('last_name', 'like', '%'.$term.'%')->orWhere('student_number', 'like', '%'.$term.'%')))->orderBy('last_name')->orderBy('first_name')->paginate(50, ['id', 'user_id', 'first_name', 'last_name', 'student_number', 'grade']);
        $students->getCollection()->transform(fn ($student) => ['id' => $student->id, 'user_id' => $student->user_id, 'label' => trim($student->first_name.' '.$student->last_name), 'detail' => $student->student_number, 'grade' => $student->grade]);

        return response()->json($students)->header('Cache-Control', 'no-store, private');
    }

    public function store(Request $request, AuditLogger $audit)
    {
        $organization = $request->attributes->get('organization');
        $data = $this->validatedClassData($request);
        $this->validateAssignments($organization->id, $data);
        $this->assertUniqueIdentity($organization->id, $data);
        $classroom = DB::transaction(function () use ($organization, $data, $audit) {
            $classroom = Classroom::create(['id' => (string) Str::ulid(), 'organization_id' => $organization->id, 'academic_year' => $data['academic_year'], 'grade' => $data['grade'], 'field_of_study' => trim($data['field_of_study'] ?? ''), 'section_name' => trim($data['section_name']), 'status' => 'active']);
            $classroom->teachers()->sync($data['teacher_ids']);
            $this->syncRoster($classroom, $data['student_ids']);
            $audit->record('classroom.created', $organization->id, $classroom, ['teacher_count' => count($data['teacher_ids']), 'student_count' => count($data['student_ids'])]);

            return $classroom->fresh();
        }, 3);

        return response()->json(['classroom' => $this->present($classroom)], 201);
    }

    public function update(Request $request, string $classroomId, AuditLogger $audit)
    {
        $organization = $request->attributes->get('organization');
        $classroom = Classroom::where('organization_id', $organization->id)->whereKey($classroomId)->firstOrFail();
        $data = $this->validatedClassData($request);
        $this->validateAssignments($organization->id, $data);
        $this->assertUniqueIdentity($organization->id, $data, $classroom->id);
        $classroom = DB::transaction(function () use ($organization, $classroom, $data, $audit) {
            $locked = Classroom::where('organization_id', $organization->id)->whereKey($classroom->id)->lockForUpdate()->firstOrFail();
            $locked->update(['academic_year' => $data['academic_year'], 'grade' => $data['grade'], 'field_of_study' => trim($data['field_of_study'] ?? ''), 'section_name' => trim($data['section_name'])]);
            $locked->teachers()->sync($data['teacher_ids']);
            $this->syncRoster($locked, $data['student_ids']);
            $audit->record('classroom.updated', $organization->id, $locked, ['teacher_count' => count($data['teacher_ids']), 'student_count' => count($data['student_ids'])]);

            return $locked->fresh();
        }, 3);

        return response()->json(['classroom' => $this->present($classroom)]);
    }

    public function previewRosterChange(Request $request, string $classroomId, ReversibleRosterChanges $changes)
    {
        $this->authorizeManagement($request);
        $organization = $request->attributes->get('organization');
        $data = $request->validate([
            'student_ids' => 'present|array|max:1000', 'student_ids.*' => 'required|ulid|distinct',
            'effective_on' => 'required|date_format:Y-m-d',
        ]);
        $classroom = Classroom::query()->where('organization_id', $organization->id)->whereKey($classroomId)->firstOrFail();

        return response()->json($changes->preview($organization->id, $classroom, $data['student_ids'], $data['effective_on']))
            ->header('Cache-Control', 'no-store, private');
    }

    public function applyRosterChange(Request $request, string $classroomId, ReversibleRosterChanges $changes, AuditLogger $audit)
    {
        $this->authorizeManagement($request);
        $organization = $request->attributes->get('organization');
        $data = $request->validate([
            'student_ids' => 'present|array|max:1000', 'student_ids.*' => 'required|ulid|distinct',
            'effective_on' => 'required|date_format:Y-m-d', 'confirm_text' => 'required|in:APPLY ROSTER',
        ]);
        $classroom = Classroom::query()->where('organization_id', $organization->id)->whereKey($classroomId)->firstOrFail();
        $batch = $changes->apply($organization->id, (string) $request->user()->id, $classroom, $data['student_ids'], $data['effective_on'], $audit);

        return response()->json(['batch' => [
            'id' => $batch->id, 'classroom_id' => $batch->classroom_id, 'academic_year' => $batch->academic_year,
            'effective_on' => $batch->effective_on?->format('Y-m-d'), 'status' => $batch->status,
            'change_count' => $batch->change_count, 'applied_at' => $batch->applied_at,
        ]], 201)->header('Cache-Control', 'no-store, private');
    }

    public function rosterBatches(Request $request)
    {
        $this->authorizeManagement($request);
        $organization = $request->attributes->get('organization');
        $filters = $request->validate([
            'classroom_id' => 'sometimes|nullable|ulid', 'status' => 'sometimes|nullable|in:applied,rolled_back',
        ]);
        $page = RosterChangeBatch::query()->where('organization_id', $organization->id)
            ->when($filters['classroom_id'] ?? null, fn ($query, $classroomId) => $query->where('classroom_id', $classroomId))
            ->when($filters['status'] ?? null, fn ($query, $status) => $query->where('status', $status))
            ->orderByDesc('created_at')->paginate(50);
        $page->getCollection()->transform(fn (RosterChangeBatch $batch) => [
            'id' => $batch->id, 'classroom_id' => $batch->classroom_id, 'academic_year' => $batch->academic_year,
            'effective_on' => $batch->effective_on?->format('Y-m-d'), 'source' => $batch->source,
            'status' => $batch->status, 'change_count' => $batch->change_count,
            'applied_at' => $batch->applied_at, 'rolled_back_at' => $batch->rolled_back_at,
        ]);

        return response()->json($page)->header('Cache-Control', 'no-store, private');
    }

    public function rollbackRosterChange(Request $request, string $batchId, ReversibleRosterChanges $changes, AuditLogger $audit)
    {
        $this->authorizeManagement($request);
        $organization = $request->attributes->get('organization');
        $data = $request->validate([
            'effective_on' => 'required|date_format:Y-m-d', 'confirm_text' => 'required|in:ROLLBACK ROSTER',
        ]);
        $batch = RosterChangeBatch::query()->where('organization_id', $organization->id)->whereKey($batchId)->firstOrFail();
        $rolledBack = $changes->rollback($organization->id, (string) $request->user()->id, $batch, $data['effective_on'], $audit);

        return response()->json(['batch' => [
            'id' => $rolledBack->id, 'status' => $rolledBack->status, 'change_count' => $rolledBack->change_count,
            'rolled_back_at' => $rolledBack->rolled_back_at,
        ]])->header('Cache-Control', 'no-store, private');
    }

    private function validatedClassData(Request $request): array
    {
        return $request->validate([
            'academic_year' => 'required|string|max:20',
            'grade' => 'required|string|max:40',
            'field_of_study' => 'sometimes|nullable|string|max:120',
            'section_name' => 'required|string|max:60',
            'teacher_ids' => 'present|array|max:100', 'teacher_ids.*' => 'required|ulid|distinct',
            'student_ids' => 'present|array|max:1000', 'student_ids.*' => 'required|ulid|distinct',
        ]);
    }

    private function validateAssignments(string $organizationId, array $data): void
    {
        $teacherIds = $this->activeMemberships($organizationId)->where('role_key', 'teacher')->whereIn('user_id', $data['teacher_ids'])->pluck('user_id');
        abort_unless($teacherIds->count() === count($data['teacher_ids']), 422, 'همه‌ی معلمان باید عضویت فعال در همین مدرسه داشته باشند.');
        $studentIds = Student::where('organization_id', $organizationId)->where('registration_status', 'active')->whereIn('id', $data['student_ids'])->pluck('id');
        abort_unless($studentIds->count() === count($data['student_ids']), 422, 'همه‌ی دانش‌آموزان باید پرونده‌ی فعال در همین مدرسه داشته باشند.');
    }

    private function assertUniqueIdentity(string $organizationId, array $data, ?string $ignoreId = null): void
    {
        $duplicate = Classroom::where('organization_id', $organizationId)->where('academic_year', $data['academic_year'])->where('grade', $data['grade'])->where('field_of_study', trim($data['field_of_study'] ?? ''))->where('section_name', trim($data['section_name']))->when($ignoreId, fn ($query) => $query->where('id', '!=', $ignoreId))->exists();
        abort_if($duplicate, 422, 'کلاسی با همین سال تحصیلی، پایه، رشته و نام بخش از قبل ثبت شده است.');
    }

    private function syncRoster(Classroom $classroom, array $studentIds): void
    {
        $organizationId = $classroom->organization_id;
        $year = $classroom->academic_year;
        $today = now()->toDateString();
        $oldRoster = StudentEnrollment::where('organization_id', $organizationId)
            ->where('academic_year', $year)->where('classroom_id', $classroom->id)->where('status', 'active')
            ->whereHas('student', fn ($student) => $student->where('organization_id', $organizationId))->pluck('student_id')->unique();
        $incoming = collect($studentIds)->unique()->values();
        $affected = $oldRoster->merge($incoming)->unique()->values();
        if ($affected->isNotEmpty()) {
            Student::where('organization_id', $organizationId)->whereIn('id', $affected)->orderBy('id')->lockForUpdate()->get(['id']);
        }

        $removed = $oldRoster->diff($incoming)->values();
        if ($removed->isNotEmpty()) {
            StudentEnrollment::where('organization_id', $organizationId)
                ->where('academic_year', $year)->where('classroom_id', $classroom->id)->where('status', 'active')->whereIn('student_id', $removed)
                ->update(['status' => 'inactive', 'ends_on' => $today, 'updated_at' => now()]);
        }

        if ($incoming->isNotEmpty()) {
            StudentEnrollment::where('organization_id', $organizationId)->where('academic_year', $year)->where('status', 'active')
                ->whereHas('student', fn ($student) => $student->where('organization_id', $organizationId))
                ->whereIn('student_id', $incoming)->where(fn ($query) => $query->whereNull('classroom_id')->orWhere('classroom_id', '!=', $classroom->id))
                ->update(['status' => 'inactive', 'ends_on' => $today, 'updated_at' => now()]);
            Student::where('organization_id', $organizationId)->whereIn('id', $incoming)->update(['grade' => $classroom->grade, 'updated_at' => now()]);
        }

        foreach ($incoming as $studentId) {
            $active = StudentEnrollment::where('organization_id', $organizationId)->where('academic_year', $year)
                ->whereHas('student', fn ($student) => $student->where('organization_id', $organizationId))
                ->where('classroom_id', $classroom->id)->where('student_id', $studentId)->where('status', 'active')
                ->orderByDesc('starts_on')->orderByDesc('created_at')->first();
            if ($active) {
                $active->update(['grade' => $classroom->grade, 'class_name' => $classroom->section_name, 'ends_on' => null]);

                continue;
            }
            StudentEnrollment::create(['id' => (string) Str::ulid(), 'organization_id' => $organizationId, 'student_id' => $studentId,
                'classroom_id' => $classroom->id, 'academic_year' => $year, 'grade' => $classroom->grade, 'class_name' => $classroom->section_name,
                'status' => 'active', 'starts_on' => $today, 'ends_on' => null]);
        }
    }

    private function present(Classroom $classroom): array
    {
        $teachers = $classroom->teachers()->where('users.status', 'active')->whereHas('memberships', fn ($query) => $query->where('organization_id', $classroom->organization_id)->where('role_key', 'teacher')->activeAt())->orderBy('name')->get(['users.id', 'users.name'])->map(fn ($user) => ['id' => $user->id, 'name' => $user->name])->values();
        $enrollments = StudentEnrollment::where('organization_id', $classroom->organization_id)->whereHas('student', fn ($student) => $student->where('organization_id', $classroom->organization_id))->where('classroom_id', $classroom->id)->where('status', 'active')->where(fn ($query) => $query->whereNull('starts_on')->orWhereDate('starts_on', '<=', today()))->where(fn ($query) => $query->whereNull('ends_on')->orWhereDate('ends_on', '>=', today()))->with(['student' => fn ($student) => $student->where('organization_id', $classroom->organization_id)->select(['id', 'organization_id', 'user_id', 'first_name', 'last_name', 'student_number', 'registration_status'])])->get()->filter(fn ($enrollment) => $enrollment->student?->registration_status === 'active')->map(fn ($enrollment) => ['id' => $enrollment->student->id, 'user_id' => $enrollment->student->user_id, 'name' => trim($enrollment->student->first_name.' '.$enrollment->student->last_name), 'student_number' => $enrollment->student->student_number])->values();

        return ['id' => $classroom->id, 'academic_year' => $classroom->academic_year, 'grade' => $classroom->grade, 'field_of_study' => $classroom->field_of_study, 'section_name' => $classroom->section_name, 'status' => $classroom->status, 'teachers' => $teachers, 'students' => $enrollments, 'student_count' => $enrollments->count(), 'created_at' => $classroom->created_at, 'updated_at' => $classroom->updated_at];
    }

    private function authorizeManagement(Request $request): void
    {
        $membership = $request->attributes->get('membership');
        abort_unless($request->user()->is_platform_admin || in_array($membership?->role_key, ['organization_admin', 'school_manager'], true) || ($membership?->hasPermission('memberships.manage') ?? false), 403, 'مدیریت کلاس‌ها در دسترس نیست.');
    }

    private function activeMemberships(string $organizationId)
    {
        return OrganizationMembership::where('organization_id', $organizationId)->activeAt()->whereHas('user', fn ($query) => $query->where('status', 'active'));
    }
}
