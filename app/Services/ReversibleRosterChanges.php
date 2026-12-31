<?php

namespace App\Services;

use App\Models\Classroom;
use App\Models\RosterChangeBatch;
use App\Models\RosterChangeItem;
use App\Models\Student;
use App\Models\StudentEnrollment;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

class ReversibleRosterChanges
{
    public function preview(string $organizationId, Classroom $classroom, array $studentIds, string $effectiveOn): array
    {
        abort_unless($classroom->organization_id === $organizationId, 404);
        abort_unless($classroom->status === 'active', 409, 'کلاس فعال نیست و تغییر فهرست آن مجاز نیست.');
        $ids = collect($studentIds)->unique()->sort()->values();
        $students = Student::query()->where('organization_id', $organizationId)->where('registration_status', 'active')->whereIn('id', $ids)->orderBy('id')->get(['id', 'first_name', 'last_name', 'student_number', 'grade']);
        abort_unless($students->count() === $ids->count(), 422, 'فهرست باید فقط شامل دانش‌آموزان فعال همین مدرسه باشد.');
        $currentIds = StudentEnrollment::query()->where('organization_id', $organizationId)->where('academic_year', $classroom->academic_year)->where('classroom_id', $classroom->id)->where('status', 'active')->pluck('student_id')->unique();
        $plans = [];
        foreach ($students as $student) {
            $active = $this->activeEnrollments($organizationId, $student->id, $classroom->academic_year);
            $this->assertUnambiguous($active);
            $current = $active->first();
            $same = $current
                && $current->classroom_id === $classroom->id
                && $current->grade === $classroom->grade
                && $current->class_name === $classroom->section_name
                && $student->grade === $classroom->grade;
            $plans[] = [
                'student_id' => $student->id,
                'student_name' => trim($student->first_name.' '.$student->last_name),
                'student_number' => $student->student_number,
                'operation' => $same ? 'unchanged' : ($current ? 'transfer' : 'enroll'),
                'from_classroom_id' => $current?->classroom_id,
                'from_grade' => $current?->grade ?? $student->grade,
                'to_classroom_id' => $classroom->id,
                'to_grade' => $classroom->grade,
            ];
        }
        $removedIds = $currentIds->diff($ids)->values();
        $removed = StudentEnrollment::query()->where('organization_id', $organizationId)->where('academic_year', $classroom->academic_year)->where('classroom_id', $classroom->id)->where('status', 'active')->whereIn('student_id', $removedIds)->with('student:id,organization_id,first_name,last_name,student_number')->get()->map(fn (StudentEnrollment $enrollment) => [
            'student_id' => $enrollment->student_id,
            'student_name' => trim(($enrollment->student?->first_name ?? '').' '.($enrollment->student?->last_name ?? '')),
            'student_number' => $enrollment->student?->student_number,
            'operation' => 'remove',
            'from_classroom_id' => $classroom->id,
            'from_grade' => $enrollment->grade,
            'to_classroom_id' => null,
            'to_grade' => null,
        ])->values()->all();

        return [
            'classroom' => ['id' => $classroom->id, 'academic_year' => $classroom->academic_year, 'grade' => $classroom->grade, 'section_name' => $classroom->section_name],
            'effective_on' => $effectiveOn,
            'changes' => array_values(array_merge($plans, $removed)),
            'counts' => collect(array_merge($plans, $removed))->countBy('operation')->all(),
            'mutated' => false,
            'requires_explicit_apply' => true,
        ];
    }

    public function apply(string $organizationId, string $actorId, Classroom $classroom, array $studentIds, string $effectiveOn, AuditLogger $audit): RosterChangeBatch
    {
        abort_unless($classroom->organization_id === $organizationId, 404);
        abort_unless($classroom->status === 'active', 409, 'کلاس فعال نیست و تغییر فهرست آن مجاز نیست.');
        $desiredIds = collect($studentIds)->unique()->sort()->values();
        $effectiveDate = Carbon::parse($effectiveOn)->toDateString();

        return DB::transaction(function () use ($organizationId, $actorId, $classroom, $desiredIds, $effectiveDate, $audit) {
            $lockedClassroom = Classroom::query()->where('organization_id', $organizationId)->whereKey($classroom->id)->lockForUpdate()->firstOrFail();
            abort_unless($lockedClassroom->status === 'active', 409, 'کلاس فعال نیست و تغییر فهرست آن مجاز نیست.');
            $students = Student::query()->where('organization_id', $organizationId)->where('registration_status', 'active')->whereIn('id', $desiredIds)->orderBy('id')->lockForUpdate()->get();
            abort_unless($students->count() === $desiredIds->count(), 422, 'فهرست باید فقط شامل دانش‌آموزان فعال همین مدرسه باشد.');
            $currentTargetIds = StudentEnrollment::query()->where('organization_id', $organizationId)->where('academic_year', $lockedClassroom->academic_year)->where('classroom_id', $lockedClassroom->id)->where('status', 'active')->pluck('student_id');
            $affectedIds = $currentTargetIds->merge($desiredIds)->unique()->sort()->values();
            $lockedStudents = Student::query()->where('organization_id', $organizationId)->whereIn('id', $affectedIds)->orderBy('id')->lockForUpdate()->get()->keyBy('id');
            $batch = RosterChangeBatch::query()->create([
                'id' => (string) Str::ulid(), 'organization_id' => $organizationId, 'classroom_id' => $lockedClassroom->id,
                'actor_id' => $actorId, 'academic_year' => $lockedClassroom->academic_year, 'effective_on' => $effectiveDate,
                'source' => 'manual', 'status' => 'applying', 'applied_at' => now(),
            ]);
            $changeCount = 0;

            foreach ($affectedIds as $studentId) {
                $student = $lockedStudents->get($studentId);
                abort_unless($student && $student->registration_status === 'active', 422, 'دانش‌آموز فعال در همین مدرسه پیدا نشد.');
                $active = $this->activeEnrollments($organizationId, $studentId, $lockedClassroom->academic_year, true);
                $this->assertUnambiguous($active);
                $targetRows = $active->where('classroom_id', $lockedClassroom->id)->values();
                $isDesired = $desiredIds->contains($studentId);
                $sameTarget = $active->count() === 1
                    && $active->first()->classroom_id === $lockedClassroom->id
                    && $active->first()->grade === $lockedClassroom->grade
                    && $active->first()->class_name === $lockedClassroom->section_name
                    && $student->grade === $lockedClassroom->grade;
                if (($isDesired && $sameTarget) || (! $isDesired && $targetRows->isEmpty())) {
                    continue;
                }

                $rowsToClose = $isDesired ? $active : $targetRows;
                foreach ($rowsToClose as $row) {
                    abort_if($row->starts_on && $row->starts_on->toDateString() > $effectiveDate, 422, 'تاریخ اثر نباید پیش از شروع ثبت‌نام فعلی باشد.');
                }
                $before = $rowsToClose->map(fn (StudentEnrollment $row) => [
                    'classroom_id' => $row->classroom_id,
                    'academic_year' => $row->academic_year,
                    'grade' => $row->grade,
                    'class_name' => $row->class_name,
                ])->values()->all();
                $beforeGrade = $student->grade;
                $operation = $isDesired ? ($before === [] ? 'enroll' : 'transfer') : 'remove';
                if ($rowsToClose->isNotEmpty()) {
                    StudentEnrollment::query()->where('organization_id', $organizationId)->whereIn('id', $rowsToClose->pluck('id'))
                        ->update(['status' => 'inactive', 'ends_on' => $effectiveDate, 'updated_at' => now()]);
                }

                $appliedEnrollmentId = null;
                $afterGrade = $beforeGrade;
                if ($isDesired) {
                    if ($student->grade !== $lockedClassroom->grade) {
                        $student->forceFill(['grade' => $lockedClassroom->grade])->save();
                        $afterGrade = $lockedClassroom->grade;
                    }
                    $appliedEnrollmentId = (string) Str::ulid();
                    StudentEnrollment::query()->create([
                        'id' => $appliedEnrollmentId, 'organization_id' => $organizationId, 'student_id' => $studentId,
                        'classroom_id' => $lockedClassroom->id, 'academic_year' => $lockedClassroom->academic_year,
                        'grade' => $lockedClassroom->grade, 'class_name' => $lockedClassroom->section_name,
                        'status' => 'active', 'starts_on' => $effectiveDate, 'ends_on' => null,
                    ]);
                }
                RosterChangeItem::query()->create([
                    'id' => (string) Str::ulid(), 'batch_id' => $batch->id, 'organization_id' => $organizationId,
                    'student_id' => $studentId, 'operation' => $operation, 'before_enrollments' => $before,
                    'before_grade' => $beforeGrade, 'after_grade' => $afterGrade, 'applied_enrollment_id' => $appliedEnrollmentId,
                ]);
                $changeCount++;
            }

            $batch->forceFill(['status' => 'applied', 'change_count' => $changeCount])->save();
            $audit->record('roster.batch.applied', $organizationId, $batch, [
                'classroom_id' => $lockedClassroom->id, 'academic_year' => $lockedClassroom->academic_year,
                'effective_on' => $effectiveDate, 'change_count' => $changeCount, 'source' => 'manual',
            ]);

            return $batch->fresh('items');
        }, 3);
    }

    public function rollback(string $organizationId, string $actorId, RosterChangeBatch $batch, string $effectiveOn, AuditLogger $audit): RosterChangeBatch
    {
        abort_unless($batch->organization_id === $organizationId, 404);
        $rollbackDate = Carbon::parse($effectiveOn)->toDateString();

        return DB::transaction(function () use ($organizationId, $actorId, $batch, $rollbackDate, $audit) {
            $lockedBatch = RosterChangeBatch::query()->where('organization_id', $organizationId)->whereKey($batch->id)->lockForUpdate()->firstOrFail();
            abort_unless($lockedBatch->status === 'applied', 409, 'این فهرست قبلاً برگردانده شده یا در وضعیت قابل برگشت نیست.');
            abort_if($rollbackDate < $lockedBatch->effective_on->toDateString(), 422, 'تاریخ بازگشت نباید پیش از تاریخ اجرای تغییر باشد.');
            $items = RosterChangeItem::query()->where('batch_id', $lockedBatch->id)->orderBy('student_id')->get();
            $prepared = [];

            foreach ($items as $item) {
                $student = Student::query()->where('organization_id', $organizationId)->whereKey($item->student_id)->lockForUpdate()->firstOrFail();
                abort_unless($student->grade === $item->after_grade, 409, 'اطلاعات پایهٔ دانش‌آموز پس از این تغییر عوض شده است؛ بازگشت خودکار متوقف شد.');
                $active = $this->activeEnrollments($organizationId, $student->id, $lockedBatch->academic_year, true);
                $before = $item->before_enrollments ?? [];
                if ($item->applied_enrollment_id) {
                    abort_unless($active->count() === 1 && $active->first()->id === $item->applied_enrollment_id, 409, 'ثبت‌نام دانش‌آموز پس از این تغییر عوض شده است؛ ابتدا تغییر جدید را بررسی کنید.');
                    abort_if($active->first()->starts_on && $active->first()->starts_on->toDateString() > $rollbackDate, 422, 'تاریخ بازگشت نباید پیش از شروع ثبت‌نام ایجادشده باشد.');
                } else {
                    abort_unless($active->isEmpty(), 409, 'برای دانش‌آموز پس از حذف از کلاس، ثبت‌نام دیگری ایجاد شده است؛ بازگشت خودکار متوقف شد.');
                }
                foreach ($before as $enrollment) {
                    if (! empty($enrollment['classroom_id'])) {
                        Classroom::query()->where('organization_id', $organizationId)->whereKey($enrollment['classroom_id'])->firstOrFail();
                    }
                }
                $prepared[] = ['item' => $item, 'student' => $student, 'active' => $active, 'before' => $before];
            }

            foreach ($prepared as $entry) {
                /** @var RosterChangeItem $item */
                $item = $entry['item'];
                /** @var Student $student */
                $student = $entry['student'];
                /** @var \Illuminate\Support\Collection<int, StudentEnrollment> $active */
                $active = $entry['active'];
                if ($active->isNotEmpty()) {
                    StudentEnrollment::query()->where('organization_id', $organizationId)->whereIn('id', $active->pluck('id'))
                        ->update(['status' => 'inactive', 'ends_on' => $rollbackDate, 'updated_at' => now()]);
                }
                foreach ($entry['before'] as $prior) {
                    StudentEnrollment::query()->create([
                        'id' => (string) Str::ulid(), 'organization_id' => $organizationId, 'student_id' => $student->id,
                        'classroom_id' => $prior['classroom_id'], 'academic_year' => $prior['academic_year'],
                        'grade' => $prior['grade'], 'class_name' => $prior['class_name'], 'status' => 'active',
                        'starts_on' => $rollbackDate, 'ends_on' => null,
                    ]);
                }
                if ($student->grade !== $item->before_grade) {
                    $student->forceFill(['grade' => $item->before_grade])->save();
                }
            }

            $lockedBatch->forceFill(['status' => 'rolled_back', 'rolled_back_by' => $actorId, 'rolled_back_at' => now()])->save();
            $audit->record('roster.batch.rolled_back', $organizationId, $lockedBatch, [
                'classroom_id' => $lockedBatch->classroom_id, 'academic_year' => $lockedBatch->academic_year,
                'effective_on' => $rollbackDate, 'change_count' => count($prepared),
            ]);

            return $lockedBatch->fresh('items');
        }, 3);
    }

    private function activeEnrollments(string $organizationId, string $studentId, string $academicYear, bool $lock = false)
    {
        $query = StudentEnrollment::query()->where('organization_id', $organizationId)->where('student_id', $studentId)
            ->where('academic_year', $academicYear)->where('status', 'active')->orderBy('id');
        if ($lock) {
            $query->lockForUpdate();
        }

        return $query->get();
    }

    private function assertUnambiguous($active): void
    {
        if ($active->count() > 1) {
            throw new ConflictHttpException('برای دانش‌آموز بیش از یک ثبت‌نام فعال در این سال وجود دارد؛ پیش از اعمال تغییر، تعارض را دستی بررسی کنید.');
        }
    }
}
