<?php

namespace App\Services;

use App\Models\Classroom;
use App\Models\GradeReportPeriod;
use App\Models\Student;
use App\Models\StudentEnrollment;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Shared source of truth for class rosters across attendance and gradebook.
 * Attendance reads the active roster on a specific day; grade reports include
 * active enrollment intervals that overlap their configured reporting period.
 */
class ClassroomRosterScope
{
    public function activeStudents(string $organizationId, Classroom $classroom, string $date): Builder
    {
        return Student::query()
            ->where('organization_id', $organizationId)
            ->where('registration_status', 'active')
            ->whereHas('enrollments', fn (Builder $enrollments) => $enrollments
                ->where('organization_id', $organizationId)
                ->where('classroom_id', $classroom->id)
                ->where('academic_year', $classroom->academic_year)
                ->where('status', 'active')
                ->where(fn (Builder $query) => $query->whereNull('starts_on')->orWhereDate('starts_on', '<=', $date))
                ->where(fn (Builder $query) => $query->whereNull('ends_on')->orWhereDate('ends_on', '>=', $date)))
            ->orderBy('last_name')->orderBy('first_name');
    }

    public function periodEnrollments(string $organizationId, Classroom $classroom, GradeReportPeriod $period): Builder
    {
        return StudentEnrollment::query()
            ->where('organization_id', $organizationId)
            ->where('classroom_id', $classroom->id)
            ->where('academic_year', $classroom->academic_year)
            ->whereIn('status', ['active', 'inactive'])
            ->where(fn (Builder $query) => $query->whereNull('starts_on')->orWhereDate('starts_on', '<=', $period->ends_on))
            ->where(fn (Builder $query) => $query->whereNull('ends_on')->orWhereDate('ends_on', '>=', $period->starts_on))
            ->whereHas('student', fn (Builder $students) => $students
                ->where('organization_id', $organizationId)
                ->where('registration_status', 'active'))
            ->with(['student' => fn (BelongsTo $student) => $student
                ->where('organization_id', $organizationId)
                ->where('registration_status', 'active')]);
    }
}
