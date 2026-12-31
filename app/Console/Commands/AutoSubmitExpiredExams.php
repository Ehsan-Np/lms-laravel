<?php

namespace App\Console\Commands;

use App\Http\Controllers\Api\ExamController;
use App\Models\ExamAttempt;
use App\Models\OrganizationMembership;
use App\Models\Student;
use App\Services\NotificationDispatcher;
use Illuminate\Console\Command;

class AutoSubmitExpiredExams extends Command
{
    protected $signature = 'exams:auto-submit-expired';

    protected $description = 'Finalize exam attempts after their hard deadline.';

    public function handle(ExamController $examController, NotificationDispatcher $notifications): int
    {
        ExamAttempt::where('status', 'in_progress')->where(function ($q) {
            $q->where('deadline_at', '<=', now())->orWhereHas('exam', fn ($exam) => $exam->whereNotNull('closes_at')->where('closes_at', '<=', now()));
        })->orderBy('deadline_at')->chunkById(100, function ($attempts) use ($examController, $notifications) {
            foreach ($attempts as $item) {
                $item->loadMissing('exam:id,organization_id');
                if (! $item->exam) {
                    continue;
                }
                $organizationId = $item->exam->organization_id;
                if ($item->student_id && ! Student::where('organization_id', $organizationId)->whereKey($item->student_id)->exists()) {
                    continue;
                }
                $examController->finalize($item, true, $organizationId);
                $attempt = $item->fresh()->load(['student' => fn ($student) => $student->where('organization_id', $organizationId)->with(['account', 'family' => fn ($family) => $family->where('organization_id', $organizationId)->where('registration_status', 'approved')->with('guardians.user')]), 'exam.organization']);
                if (! $attempt || ! $attempt->exam) {
                    continue;
                }
                $org = $attempt->exam->organization;
                if ($attempt->status === 'graded') {
                    if ($attempt->student?->account) {
                        $notifications->notify($attempt->student->account, $org, 'exam.graded', 'نتیجه‌ی آزمون آماده است', 'نتیجه‌ی آزمون «'.$attempt->exam->title.'» در پنل دانش‌آموز قابل مشاهده است.', ['exam_id' => $attempt->exam_id, 'attempt_id' => $attempt->id], 'student');
                    }
                    foreach ($attempt->student?->family?->guardians ?? [] as $guardian) {
                        if ($guardian->user && ! $guardian->is_deceased) {
                            $notifications->notify($guardian->user, $org, 'exam.graded', 'نتیجه‌ی آزمون آماده است', 'نتیجه‌ی آزمون دانش‌آموز در پنل والدین قابل مشاهده است.', ['exam_id' => $attempt->exam_id, 'attempt_id' => $attempt->id, 'student_id' => $attempt->student_id], 'guardian');
                        }
                    }
                } elseif ($attempt->status === 'pending_grading') {
                    $teachers = OrganizationMembership::where('organization_id', $attempt->exam->organization_id)->activeAt()->whereHas('user', fn ($q) => $q->where('status', 'active'))->where('role_key', 'teacher')->with('user')->get()->pluck('user')->filter()->unique('id');
                    foreach ($teachers as $teacher) {
                        $notifications->notify($teacher, $org, 'exam.pending_grading', 'پاسخ‌نامه در انتظار نمره‌دهی است', 'یک پاسخ‌نامه‌ی تشریحی پس از پایان زمان آزمون برای بررسی ارسال شده است.', ['exam_id' => $attempt->exam_id, 'attempt_id' => $attempt->id], 'teacher');
                    }
                }
            }
        });

        return self::SUCCESS;
    }
}
