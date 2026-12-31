<?php

namespace App\Services;

/** Constraint solver. Hard constraints are checked during search; quality preferences only affect the score. */
class TimetableGenerator
{
    public function generate(array $input, int $nodeLimit = 100000, int $seed = 1): array
    {
        $periods = array_values(array_filter($input['periods'] ?? [], fn ($p) => (bool) ($p['is_teaching'] ?? true)));
        usort($periods, fn ($left, $right) => [(int) $left['day_of_week'], (int) $left['period_number']] <=> [(int) $right['day_of_week'], (int) $right['period_number']]);
        $dayRanks = [];
        foreach ($periods as &$period) {
            $day = (string) $period['day_of_week'];
            $period['_teaching_rank'] = $dayRanks[$day] = ($dayRanks[$day] ?? 0) + 1;
        }
        unset($period);
        $rooms = $input['rooms'] ?? [];
        $classSizes = $input['class_sizes'] ?? [];
        $classroomRooms = $input['classroom_rooms'] ?? [];
        $assignments = array_values($input['assignments'] ?? []);
        $unavailable = array_fill_keys(array_map(fn ($a) => $a['teacher_user_id'].'|'.$a['period_id'], $input['unavailable'] ?? []), true);
        $preferenceScores = [];
        foreach ($input['preferences'] ?? [] as $preference) {
            $preferenceScores[$preference['teacher_user_id'].'|'.$preference['period_id']] = (int) $preference['preference_score'];
        }
        $teacherLimits = [];
        foreach ($input['teacher_limits'] ?? [] as $limit) {
            $teacherLimits[$limit['teacher_user_id']] = $limit;
        }
        if (! $periods || ! $assignments) {
            return $this->failure('برای تولید برنامه باید دست‌کم یک زنگ آموزشی و یک تخصیص درس فعال باشد.');
        }

        $periodById = [];
        $slotsByDay = [];
        foreach ($periods as $period) {
            $periodById[$period['id']] = $period;
            $slotsByDay[(string) $period['day_of_week']][] = $period;
        }
        $assignmentById = [];
        foreach ($assignments as $a) {
            $assignmentById[$a['id']] = $a;
        }

        $candidatesFor = function (array $a) use ($periods, $rooms, $unavailable, $classSizes, $classroomRooms, $preferenceScores, $seed): array {
            $roomIds = [null];
            $eligibleRoom = fn ($room) => ! empty($room['active']) && (empty($room['capacity']) || (int) $room['capacity'] >= (int) ($classSizes[$a['classroom_id']] ?? 0));
            $fixedRoom = $classroomRooms[$a['classroom_id']] ?? null;
            if (! empty($a['required_room_type']) || $fixedRoom !== null) {
                // A class's fixed room is a hard constraint even for lessons that also require a special room type.
                $roomIds = array_values(array_map(fn ($room) => $room['id'], array_filter($rooms, fn ($room) => $eligibleRoom($room)
                    && ($fixedRoom === null || $room['id'] === $fixedRoom)
                    && (empty($a['required_room_type']) || $room['room_type'] === $a['required_room_type'])
                )));
                if (! $roomIds) {
                    return [];
                }
            }
            $candidates = [];
            foreach ($periods as $period) {
                if (isset($unavailable[$a['teacher_user_id'].'|'.$period['id']])) {
                    continue;
                }
                foreach ($roomIds as $roomId) {
                    $candidates[] = ['period' => $period, 'room_id' => $roomId];
                }
            }
            // Stable per-run variation makes alternative scenarios distinct without changing hard rules.
            usort($candidates, function ($left, $right) use ($a, $preferenceScores, $seed) {
                $leftScore = $preferenceScores[$a['teacher_user_id'].'|'.$left['period']['id']] ?? 0;
                $rightScore = $preferenceScores[$a['teacher_user_id'].'|'.$right['period']['id']] ?? 0;
                if ($leftScore !== $rightScore) {
                    return $rightScore <=> $leftScore;
                }

                return strcmp(hash('sha256', $seed.'|'.$a['id'].'|'.$left['period']['id'].'|'.($left['room_id'] ?? '')), hash('sha256', $seed.'|'.$a['id'].'|'.$right['period']['id'].'|'.($right['room_id'] ?? '')));
            });

            return $candidates;
        };

        $domains = [];
        foreach ($assignments as $assignment) {
            $domains[$assignment['id']] = $candidatesFor($assignment);
        }
        $preflight = $this->preflight($assignments, $domains, $periods, $teacherLimits);
        if ($preflight) {
            return $this->failure($preflight);
        }

        $groupLimits = [];
        $ordered = [];
        foreach ($assignments as $assignment) {
            $group = $assignment['classroom_id'].'|'.mb_strtolower(trim($assignment['subject']));
            $groupLimits[$group] = min($groupLimits[$group] ?? (int) ($assignment['max_per_day'] ?? 1), (int) ($assignment['max_per_day'] ?? 1));
            $ordered[] = $assignment + ['_daily_group' => $group];
        }
        foreach ($ordered as &$assignment) {
            $assignment['_daily_limit'] = $groupLimits[$assignment['_daily_group']];
        }
        unset($assignment);
        usort($ordered, fn ($left, $right) => (count($domains[$left['id']]) <=> count($domains[$right['id']])) ?: ((int) $right['weekly_sessions'] <=> (int) $left['weekly_sessions']));
        $slotsByClass = $slotsByTeacher = $slotsByRoom = $dailyCounts = $entries = $sessionCounts = $teacherWeeklyCounts = $teacherDailyCounts = [];
        $remaining = [];
        foreach ($assignments as $assignment) {
            $remaining[$assignment['id']] = (int) $assignment['weekly_sessions'];
        }
        $nodes = 0;

        $fits = function (array $assignment, array $candidate) use (&$slotsByClass, &$slotsByTeacher, &$slotsByRoom, &$dailyCounts, &$teacherWeeklyCounts, &$teacherDailyCounts, $teacherLimits): bool {
            $period = $candidate['period'];
            $periodId = $period['id'];
            $day = (string) $period['day_of_week'];
            $classId = $assignment['classroom_id'];
            $teacherId = $assignment['teacher_user_id'];
            if (isset($slotsByClass[$classId][$periodId]) || isset($slotsByTeacher[$teacherId][$periodId])) {
                return false;
            }
            if ($candidate['room_id'] !== null && isset($slotsByRoom[$candidate['room_id']][$periodId])) {
                return false;
            }
            $limits = $teacherLimits[$teacherId] ?? [];
            if (isset($limits['max_weekly_sessions']) && $limits['max_weekly_sessions'] !== null && ($teacherWeeklyCounts[$teacherId] ?? 0) >= (int) $limits['max_weekly_sessions']) {
                return false;
            }
            if (isset($limits['max_daily_sessions']) && $limits['max_daily_sessions'] !== null && ($teacherDailyCounts[$teacherId][$day] ?? 0) >= (int) $limits['max_daily_sessions']) {
                return false;
            }
            if (($dailyCounts[$assignment['_daily_group']][$day] ?? 0) >= (int) $assignment['_daily_limit']) {
                return false;
            }

            return true;
        };
        $place = function (array $assignment, array $candidate, bool $add) use (&$slotsByClass, &$slotsByTeacher, &$slotsByRoom, &$dailyCounts, &$entries, &$sessionCounts, &$teacherWeeklyCounts, &$teacherDailyCounts): void {
            $period = $candidate['period'];
            $periodId = $period['id'];
            $day = (string) $period['day_of_week'];
            $classId = $assignment['classroom_id'];
            $teacherId = $assignment['teacher_user_id'];
            $assignmentId = $assignment['id'];
            $dailyGroup = $assignment['_daily_group'];
            if ($add) {
                $slotsByClass[$classId][$periodId] = true;
                $slotsByTeacher[$teacherId][$periodId] = true;
                if ($candidate['room_id'] !== null) {
                    $slotsByRoom[$candidate['room_id']][$periodId] = true;
                }
                $dailyCounts[$dailyGroup][$day] = ($dailyCounts[$dailyGroup][$day] ?? 0) + 1;
                $teacherWeeklyCounts[$teacherId] = ($teacherWeeklyCounts[$teacherId] ?? 0) + 1;
                $teacherDailyCounts[$teacherId][$day] = ($teacherDailyCounts[$teacherId][$day] ?? 0) + 1;
                $sessionCounts[$assignmentId] = ($sessionCounts[$assignmentId] ?? 0) + 1;
                $entries[] = ['teaching_assignment_id' => $assignmentId, 'classroom_id' => $classId, 'teacher_user_id' => $teacherId, 'period_id' => $periodId, 'room_id' => $candidate['room_id'], 'session_number' => $sessionCounts[$assignmentId]];
            } else {
                unset($slotsByClass[$classId][$periodId], $slotsByTeacher[$teacherId][$periodId]);
                if ($candidate['room_id'] !== null) {
                    unset($slotsByRoom[$candidate['room_id']][$periodId]);
                }
                $dailyCounts[$dailyGroup][$day]--;
                $teacherWeeklyCounts[$teacherId]--;
                $teacherDailyCounts[$teacherId][$day]--;
                $sessionCounts[$assignmentId]--;
                array_pop($entries);
            }
        };

        $search = function (int $index) use (&$search, &$nodes, $nodeLimit, $ordered, &$remaining, $domains, $fits, $place): bool {
            if ($index >= count($ordered)) {
                return true;
            }
            $assignment = $ordered[$index];
            $id = $assignment['id'];
            if ($remaining[$id] === 0) {
                return $search($index + 1);
            }
            if (++$nodes > $nodeLimit) {
                return false;
            }
            foreach ($domains[$id] as $candidate) {
                if (! $fits($assignment, $candidate)) {
                    continue;
                }
                $place($assignment, $candidate, true);
                $remaining[$id]--;
                $complete = $remaining[$id] > 0 ? $search($index) : $search($index + 1);
                if ($complete) {
                    return true;
                }
                $remaining[$id]++;
                $place($assignment, $candidate, false);
            }

            return false;
        };

        if (! $search(0)) {
            return ['feasible' => false, 'entries' => [], 'score' => 0, 'nodes' => $nodes, 'diagnostics' => [$nodes > $nodeLimit
                ? 'به سقف جست‌وجوی این سناریو رسیدیم؛ برنامهٔ کامل پیدا نشد. محدودیت‌ها یا تعداد جلسات را بازبینی کنید.'
                : 'با ترکیب محدودیت‌های سخت فعلی برنامهٔ کامل پیدا نشد. ساعات، عدم‌دسترسی معلم‌ها و اتاق‌های ویژه را بازبینی کنید.']];
        }

        return ['feasible' => true, 'entries' => $entries, 'score' => max(0, $this->score($entries, $assignmentById, $periodById, $preferenceScores)), 'nodes' => $nodes, 'diagnostics' => []];
    }

    private function preflight(array $assignments, array $domains, array $periods, array $teacherLimits): ?string
    {
        $teachingSlots = count($periods);
        $totalDemand = 0;
        $classDemand = $teacherDemand = $classSlots = $teacherSlots = $teacherDays = $subjectDemand = $subjectLimits = [];
        foreach ($assignments as $assignment) {
            $sessions = (int) $assignment['weekly_sessions'];
            $totalDemand += $sessions;
            $classDemand[$assignment['classroom_id']] = ($classDemand[$assignment['classroom_id']] ?? 0) + $sessions;
            $teacherDemand[$assignment['teacher_user_id']] = ($teacherDemand[$assignment['teacher_user_id']] ?? 0) + $sessions;
            $subjectGroup = $assignment['classroom_id'].'|'.mb_strtolower(trim($assignment['subject']));
            $subjectDemand[$subjectGroup] = ($subjectDemand[$subjectGroup] ?? 0) + $sessions;
            $subjectLimits[$subjectGroup] = min($subjectLimits[$subjectGroup] ?? (int) ($assignment['max_per_day'] ?? 1), (int) ($assignment['max_per_day'] ?? 1));
            $candidatePeriods = [];
            foreach ($domains[$assignment['id']] as $candidate) {
                $candidatePeriods[$candidate['period']['id']] = $candidate['period'];
            }
            if (! $candidatePeriods) {
                return 'هیچ زنگ در دسترسی برای «'.$assignment['subject'].'» با اتاق موردنیاز و زمان‌های آزاد معلم وجود ندارد.';
            }
            $byDay = [];
            foreach ($candidatePeriods as $period) {
                $byDay[(string) $period['day_of_week']] = ($byDay[(string) $period['day_of_week']] ?? 0) + 1;
                $teacherSlots[$assignment['teacher_user_id']][$period['id']] = true;
                $teacherDays[$assignment['teacher_user_id']][(string) $period['day_of_week']][$period['id']] = true;
            }
            $maxPerDay = (int) ($assignment['max_per_day'] ?? 1);
            $capacity = array_sum(array_map(fn ($number) => min($number, $maxPerDay), $byDay));
            if ($sessions > $capacity) {
                return 'جلسات هفتگی «'.$assignment['subject'].'» از ظرفیت زنگ‌های آزاد معلم یا سقف جلسات روزانه بیشتر است.';
            }
            foreach ($periods as $period) {
                $classSlots[$assignment['classroom_id']][$period['id']] = true;
            }
        }
        $workingDays = count(array_unique(array_map(fn ($period) => (string) $period['day_of_week'], $periods)));
        foreach ($subjectDemand as $group => $demand) {
            if ($demand > $workingDays * $subjectLimits[$group]) {
                return 'جلسات یک درس در کلاس از سقف تکرار روزانه در روزهای کاری بیشتر است.';
            }
        }
        foreach ($classDemand as $classId => $demand) {
            if ($demand > count($classSlots[$classId] ?? [])) {
                return 'مجموع جلسات مصوب یک کلاس از تعداد زنگ‌های آموزشی هفته بیشتر است.';
            }
        }
        foreach ($teacherDemand as $teacherId => $demand) {
            if ($demand > count($teacherSlots[$teacherId] ?? [])) {
                return 'مجموع جلسات یک معلم از تعداد زنگ‌های در دسترس او بیشتر است.';
            }
            $limits = $teacherLimits[$teacherId] ?? [];
            if (isset($limits['max_weekly_sessions']) && $limits['max_weekly_sessions'] !== null && $demand > (int) $limits['max_weekly_sessions']) {
                return 'ساعات مصوب یک معلم از سقف هفتگی کاری او بیشتر است.';
            }
            if (isset($limits['max_daily_sessions']) && $limits['max_daily_sessions'] !== null) {
                $dailyCapacity = array_sum(array_map(fn ($slots) => min(count($slots), (int) $limits['max_daily_sessions']), $teacherDays[$teacherId] ?? []));
                if ($demand > $dailyCapacity) {
                    return 'ساعات مصوب یک معلم از سقف روزانهٔ کاری او بیشتر است.';
                }
            }
        }
        if ($totalDemand > count($classDemand) * $teachingSlots) {
            return 'مجموع جلسات مصوب مدرسه از ظرفیت هفتگی کلاس‌ها بیشتر است.';
        }

        return null;
    }

    private function score(array $entries, array $assignments, array $periods, array $preferences): int
    {
        $score = 1000;
        $classDays = $teacherDays = $subjectDays = [];
        foreach ($entries as $entry) {
            $assignment = $assignments[$entry['teaching_assignment_id']];
            $period = $periods[$entry['period_id']];
            $day = (string) $period['day_of_week'];
            $number = (int) ($period['_teaching_rank'] ?? $period['period_number']);
            $classId = $assignment['classroom_id'];
            $teacherId = $assignment['teacher_user_id'];
            $score += max(0, 6 - $number) * (int) ($assignment['difficulty'] ?? 3);
            $score += 35 * (int) ($preferences[$assignment['teacher_user_id'].'|'.$entry['period_id']] ?? 0);
            $classDays[$classId][$day][$number] = true;
            $teacherDays[$teacherId][$day][$number] = true;
            $subject = mb_strtolower(trim($assignment['subject']));
            $subjectDays[$classId][$day][$subject] = ($subjectDays[$classId][$day][$subject] ?? 0) + 1;
        }
        foreach ($classDays as $days) {
            foreach ($days as $numbers) {
                $ordered = array_keys($numbers);
                sort($ordered);
                for ($i = 1; $i < count($ordered); $i++) {
                    if ($ordered[$i] - $ordered[$i - 1] > 1) {
                        $score -= 25 * ($ordered[$i] - $ordered[$i - 1] - 1);
                    }
                }
            }
        }
        foreach ($teacherDays as $days) {
            foreach ($days as $numbers) {
                $ordered = array_keys($numbers);
                sort($ordered);
                for ($i = 1; $i < count($ordered); $i++) {
                    if ($ordered[$i] - $ordered[$i - 1] > 1) {
                        $score -= 5 * ($ordered[$i] - $ordered[$i - 1] - 1);
                    }
                }
            }
        }
        foreach ($subjectDays as $days) {
            foreach ($days as $subjects) {
                foreach ($subjects as $count) {
                    if ($count > 1) {
                        $score -= 30 * ($count - 1);
                    }
                }
            }
        }

        return $score;
    }

    private function failure(string $message): array
    {
        return ['feasible' => false, 'entries' => [], 'score' => 0, 'nodes' => 0, 'diagnostics' => [$message]];
    }
}
