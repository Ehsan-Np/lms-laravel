<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Student;
use App\Services\AuditLogger;
use App\Services\StudentAccessScope;
use Illuminate\Http\Request;

class StudentController extends Controller
{
    public function index(Request $request)
    {
        $org = $request->attributes->get('organization');
        $query = $this->canReadAll($request)
            ? Student::where('organization_id', $org->id)->where('registration_status', 'active')
            : app(StudentAccessScope::class)->forActiveRole($org->id, $request->user(), $request->attributes->get('membership'));

        return $query->with(['enrollments' => fn ($enrollments) => $enrollments->where('organization_id', $org->id)->where(fn ($scope) => $scope->whereNull('classroom_id')->orWhereHas('classroom', fn ($classroom) => $classroom->where('organization_id', $org->id)))])->orderBy('last_name')->orderBy('first_name')->paginate(50);
    }

    public function show(Request $request, string $studentId, AuditLogger $audit)
    {
        $org = $request->attributes->get('organization');
        $student = Student::where('organization_id', $org->id)->whereKey($studentId)->where('registration_status', 'active')->with(['enrollments' => fn ($enrollments) => $enrollments->where('organization_id', $org->id)->where(fn ($scope) => $scope->whereNull('classroom_id')->orWhereHas('classroom', fn ($classroom) => $classroom->where('organization_id', $org->id)))])->firstOrFail();
        $allowed = $this->canReadAll($request) || app(StudentAccessScope::class)->forActiveRole($org->id, $request->user(), $request->attributes->get('membership'))->whereKey($student->id)->exists();
        abort_unless($allowed, 403);
        $audit->record('student.profile.viewed', $org->id, $student);

        return response()->json(['student' => $student->makeVisible(['created_at', 'updated_at']), 'enrollments' => $student->enrollments]);
    }

    private function canReadAll(Request $request): bool
    {
        $membership = $request->attributes->get('membership');

        return $request->user()->is_platform_admin || in_array($membership?->role_key, ['organization_admin', 'school_manager', 'teacher'], true) || ($membership?->hasPermission('students.read') ?? false);
    }
}
