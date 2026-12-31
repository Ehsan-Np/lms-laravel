<?php

namespace App\Services;

use App\Models\AttendanceRepeatedAbsenceEvent;
use App\Models\AttendanceRepeatedAbsencePolicy;
use App\Models\AttendanceSession;
use App\Models\Classroom;
use App\Models\Family;
use App\Models\FamilyGuardian;
use App\Models\Organization;
use App\Models\OrganizationMembership;
use App\Models\Student;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class RepeatedAbsencePolicyService
{
    public function __construct(private readonly NotificationDispatcher $notifications, private readonly AuditLogger $audit) {}

    public function processSubmittedSession(AttendanceSession $session): void
    {
        $organization = Organization::whereKey($session->organization_id)->first();
        $policy = AttendanceRepeatedAbsencePolicy::where('organization_id', $session->organization_id)->first();
        if (! $organization || ! $policy || ! $policy->enabled) {
            return;
        }

        $classroom = Classroom::where('organization_id', $organization->id)->whereKey($session->classroom_id)->first();
        if (! $classroom) {
            return;
        }
        $scopeKey = match ($policy->scope_mode) {
            'grade' => 'grade:'.$classroom->academic_year.':'.$classroom->grade,
            'student' => 'student:all',
            default => 'classroom:'.$classroom->id,
        };
        $sessionStudentIds = $session->records()->pluck('student_id')->unique()->values();
        $trackedStudentIds = AttendanceRepeatedAbsenceEvent::where('organization_id', $organization->id)
            ->where('policy_id', $policy->id)->where('scope_key', $scopeKey)->whereIn('student_id', $sessionStudentIds)->pluck('student_id');
        $sessionStudentIdsWithRelevantStatus = DB::table('attendance_records as ar')
            ->leftJoin('attendance_status_definitions as asd', function ($join) use ($organization) {
                $join->on('asd.code', '=', 'ar.status')->where('asd.organization_id', '=', $organization->id);
            })
            ->where('ar.organization_id', $organization->id)->where('ar.attendance_session_id', $session->id)
            ->whereRaw('COALESCE(asd.counts_as_opportunity, 1) = 1')
            ->whereIn(DB::raw('COALESCE(asd.classification, ar.status)'), ['absent', 'late', 'excused'])
            ->pluck('ar.student_id');
        $studentIds = $sessionStudentIdsWithRelevantStatus->merge($trackedStudentIds)->unique()->values();
        foreach ($studentIds as $studentId) {
            $student = Student::where('organization_id', $organization->id)->where('registration_status', 'active')->whereKey($studentId)->first();
            if (! $student) {
                continue;
            }
            $counts = $this->counts($organization->id, $student->id, $policy, $classroom);
            $weighted = $counts['absent_count']
                + ($policy->count_late ? $counts['late_count'] * (float) $policy->late_weight : 0)
                + ($policy->count_excused ? $counts['excused_count'] : 0);
            $percentageNumerator = min($weighted, (float) $counts['opportunities']);
            $percentage = $counts['opportunities'] > 0 ? round($percentageNumerator / $counts['opportunities'] * 100, 2) : 0.0;
            $thresholdValue = $policy->threshold_mode === 'percentage' ? (float) $policy->percentage_threshold : (float) $policy->threshold;
            $metricValue = $policy->threshold_mode === 'percentage' ? $percentage : $weighted;
            $meetsThreshold = $metricValue >= $thresholdValue;
            $action = $policy->follow_up_action;
            $escalationLevel = 0;
            foreach (($policy->escalation_rules ?? []) as $index => $rule) {
                if ($metricValue >= (float) $rule['minimum_value']) {
                    $action = $rule['action'];
                    $escalationLevel = $index + 1;
                }
            }

            DB::transaction(function () use ($organization, $policy, $student, $counts, $weighted, $metricValue, $meetsThreshold, $action, $escalationLevel, $session, $scopeKey) {
                $event = AttendanceRepeatedAbsenceEvent::where('organization_id', $organization->id)
                    ->where('policy_id', $policy->id)->where('student_id', $student->id)->where('scope_key', $scopeKey)->lockForUpdate()->first();
                if (! $event) {
                    $event = AttendanceRepeatedAbsenceEvent::create([
                        'id' => (string) Str::ulid(), 'organization_id' => $organization->id,
                        'policy_id' => $policy->id, 'student_id' => $student->id, 'scope_key' => $scopeKey,
                    ]);
                }
                $previousEscalationLevel = (int) $event->last_escalation_level;
                $event->fill([
                    'status' => $meetsThreshold ? 'threshold_met' : 'below_threshold',
                    'absent_count' => $counts['absent_count'], 'late_count' => $counts['late_count'],
                    'excused_count' => $counts['excused_count'], 'weighted_total' => round($weighted, 2),
                    'last_evaluated_at' => now(), 'last_action' => $meetsThreshold ? $action : 'none',
                    'last_escalation_level' => $meetsThreshold ? $escalationLevel : 0,
                ]);
                $newEscalation = $escalationLevel > $previousEscalationLevel;
                if ($meetsThreshold && $action !== 'report_only' && ($newEscalation || $this->cooldownExpired($event, (int) $policy->cooldown_days))) {
                    $recipientCount = $this->notifyRecipients($organization, $student, $event, $policy, $counts, $weighted, $session, $action, $metricValue);
                    if ($recipientCount > 0) {
                        $event->last_action_at = now();
                        $this->audit->record('attendance.repeated_absence.action_taken', $organization->id, $student, [
                            'policy_id' => $policy->id, 'action' => $action,
                            'weighted_total' => round($weighted, 2), 'metric_value' => $metricValue,
                            'threshold_mode' => $policy->threshold_mode, 'scope_mode' => $policy->scope_mode, 'scope_key' => $event->scope_key, 'escalation_level' => $escalationLevel,
                            'recipient_count' => $recipientCount,
                        ]);
                    }
                }
                $event->save();
            }, 3);
        }
    }

    private function counts(string $organizationId, string $studentId, AttendanceRepeatedAbsencePolicy $policy, Classroom $classroom): array
    {
        $from = now()->subDays(max(0, $policy->lookback_days - 1))->toDateString();
        $to = now()->toDateString();
        $base = DB::table('attendance_records as ar')
            ->join('attendance_sessions as s', function ($join) use ($organizationId) {
                $join->on('s.id', '=', 'ar.attendance_session_id')->where('s.organization_id', '=', $organizationId);
            })
            ->join('classrooms as c', function ($join) use ($organizationId) {
                $join->on('c.id', '=', 's.classroom_id')->where('c.organization_id', '=', $organizationId)->where('c.status', '=', 'active');
            })
            ->leftJoin('attendance_status_definitions as asd', function ($join) use ($organizationId) {
                $join->on('asd.code', '=', 'ar.status')->where('asd.organization_id', '=', $organizationId);
            })
            ->where('ar.organization_id', $organizationId)->where('ar.student_id', $studentId)
            ->when($policy->scope_mode === 'classroom', fn ($query) => $query->where('s.classroom_id', $classroom->id))
            ->when($policy->scope_mode === 'grade', fn ($query) => $query->where('c.academic_year', $classroom->academic_year)->where('c.grade', $classroom->grade))
            ->where('s.status', 'submitted')->whereDate('s.attendance_date', '>=', $from)->whereDate('s.attendance_date', '<=', $to);

        if ($policy->measurement_unit === 'days') {
            $days = $base->selectRaw('DATE(s.attendance_date) AS attendance_day')
                ->selectRaw("MAX(CASE WHEN COALESCE(asd.counts_as_opportunity, 1) = 1 AND COALESCE(asd.classification, ar.status) = 'absent' THEN 1 ELSE 0 END) AS absent_count")
                ->selectRaw("MAX(CASE WHEN COALESCE(asd.counts_as_opportunity, 1) = 1 AND COALESCE(asd.classification, ar.status) = 'late' THEN 1 ELSE 0 END) AS late_count")
                ->selectRaw("MAX(CASE WHEN COALESCE(asd.counts_as_opportunity, 1) = 1 AND COALESCE(asd.classification, ar.status) = 'excused' THEN 1 ELSE 0 END) AS excused_count")
                ->selectRaw('MAX(CASE WHEN COALESCE(asd.counts_as_opportunity, 1) = 1 THEN 1 ELSE 0 END) AS opportunity_count')
                ->groupBy(DB::raw('DATE(s.attendance_date)'))->get();

            return [
                'absent_count' => (int) $days->sum('absent_count'),
                'late_count' => (int) $days->sum('late_count'),
                'excused_count' => (int) $days->sum('excused_count'),
                'opportunities' => (int) $days->sum('opportunity_count'),
            ];
        }

        $rows = $base->selectRaw('COALESCE(asd.classification, ar.status) AS status')->selectRaw('COALESCE(asd.counts_as_opportunity, 1) AS counts_as_opportunity')->get();

        return [
            'absent_count' => $rows->where('counts_as_opportunity', 1)->where('status', 'absent')->count(),
            'late_count' => $rows->where('counts_as_opportunity', 1)->where('status', 'late')->count(),
            'excused_count' => $rows->where('counts_as_opportunity', 1)->where('status', 'excused')->count(),
            'opportunities' => $rows->where('counts_as_opportunity', 1)->count(),
        ];
    }

    private function cooldownExpired(AttendanceRepeatedAbsenceEvent $event, int $cooldownDays): bool
    {
        if (! $event->last_action_at || $cooldownDays === 0) {
            return true;
        }

        return $event->last_action_at->lte(now()->subDays($cooldownDays));
    }

    private function notifyRecipients(Organization $organization, Student $student, AttendanceRepeatedAbsenceEvent $event, AttendanceRepeatedAbsencePolicy $policy, array $counts, float $weighted, AttendanceSession $session, string $action, float $metricValue): int
    {
        $recipientCount = 0;
        $studentName = trim($student->first_name.' '.$student->last_name);
        $unit = $policy->threshold_mode === 'percentage' ? 'درصد غیبت' : 'امتیاز';
        $configuredThreshold = $policy->threshold_mode === 'percentage' ? $policy->percentage_threshold : $policy->threshold;
        $body = $studentName.' به آستانهٔ پیگیری غیبت مکرر رسیده است ('.$unit.' '.$metricValue.' از '.$configuredThreshold.'). لطفاً سوابق را بررسی کنید.';
        $metadata = [
            'attendance_repeated_absence_event_id' => $event->id,
            'student_id' => $student->id,
            'student_name' => $studentName,
            'date' => $session->attendance_date?->format('Y-m-d'),
            'classroom' => trim($session->classroom?->grade.' '.$session->classroom?->section_name),
            'absent_count' => $counts['absent_count'],
            'late_count' => $counts['late_count'],
            'excused_count' => $counts['excused_count'],
            'weighted_total' => round($weighted, 2),
            'count' => $metricValue,
            'threshold' => $configuredThreshold,
            'metric_value' => $metricValue,
            'threshold_mode' => $policy->threshold_mode,
            'escalation_action' => $action,
            'lookback_days' => $policy->lookback_days,
        ];
        if (in_array($action, ['notify_guardian', 'notify_both'], true)) {
            $family = $student->family_id ? Family::where('organization_id', $organization->id)->whereKey($student->family_id)->where('registration_status', 'approved')->first() : null;
            if ($family) {
                $guardians = FamilyGuardian::where('family_id', $family->id)->where('is_deceased', false)->whereNotNull('user_id')
                    ->whereHas('user.memberships', fn ($memberships) => $memberships->where('organization_id', $organization->id)->where('role_key', 'guardian')->activeAt())
                    ->with('user')->get()->filter(fn (FamilyGuardian $guardian) => $guardian->user?->status === 'active');
                foreach ($guardians as $guardian) {
                    $this->notifications->notify($guardian->user, $organization, 'attendance.repeated_absence', 'نیاز به پیگیری حضور و غیاب', $body, $metadata, 'guardian');
                    $recipientCount++;
                }
            }
        }
        if (in_array($action, ['notify_school_manager', 'notify_both'], true)) {
            $managers = OrganizationMembership::where('organization_id', $organization->id)->whereIn('role_key', ['organization_admin', 'school_manager'])
                ->activeAt()->with('user')->get()->filter(fn (OrganizationMembership $membership) => $membership->user?->status === 'active')->unique('user_id');
            foreach ($managers as $manager) {
                $this->notifications->notify($manager->user, $organization, 'attendance.repeated_absence', 'نیاز به پیگیری حضور و غیاب', $body, $metadata, 'staff');
                $recipientCount++;
            }
        }

        return $recipientCount;
    }
}
