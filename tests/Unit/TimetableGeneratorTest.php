<?php

namespace Tests\Unit;

use App\Services\TimetableGenerator;
use Tests\TestCase;

class TimetableGeneratorTest extends TestCase
{
    private function period(string $id, int $day, int $number): array
    {
        return ['id' => $id, 'day_of_week' => $day, 'period_number' => $number, 'is_teaching' => true];
    }

    private function assignment(string $id, string $class, string $teacher, int $sessions = 1, string $subject = 'ریاضی'): array
    {
        return ['id' => $id, 'classroom_id' => $class, 'teacher_user_id' => $teacher, 'subject' => $subject, 'weekly_sessions' => $sessions, 'max_per_day' => 1, 'difficulty' => 3];
    }

    public function test_a_teacher_is_never_assigned_to_two_classes_in_one_slot(): void
    {
        $result = app(TimetableGenerator::class)->generate([
            'periods' => [$this->period('sat-1', 0, 1), $this->period('sun-1', 1, 1)],
            'assignments' => [$this->assignment('a', 'class-a', 'teacher-x'), $this->assignment('b', 'class-b', 'teacher-x')],
            'rooms' => [], 'unavailable' => [],
        ]);
        $this->assertTrue($result['feasible']);
        $slots = array_map(fn ($entry) => $entry['teacher_user_id'].'|'.$entry['period_id'], $result['entries']);
        $this->assertCount(count(array_unique($slots)), $slots);
    }

    public function test_same_teacher_and_only_one_available_period_is_infeasible(): void
    {
        $result = app(TimetableGenerator::class)->generate([
            'periods' => [$this->period('sat-1', 0, 1)],
            'assignments' => [$this->assignment('a', 'class-a', 'teacher-x'), $this->assignment('b', 'class-b', 'teacher-x')],
            'rooms' => [], 'unavailable' => [],
        ]);
        $this->assertFalse($result['feasible']);
        $this->assertSame([], $result['entries']);
    }

    public function test_class_cannot_be_booked_twice_in_one_period(): void
    {
        $result = app(TimetableGenerator::class)->generate([
            'periods' => [$this->period('sat-1', 0, 1)],
            'assignments' => [$this->assignment('a', 'class-a', 'teacher-x'), $this->assignment('b', 'class-a', 'teacher-y')],
            'rooms' => [], 'unavailable' => [],
        ]);
        $this->assertFalse($result['feasible']);
    }

    public function test_teacher_unavailability_is_a_hard_constraint(): void
    {
        $result = app(TimetableGenerator::class)->generate([
            'periods' => [$this->period('sat-1', 0, 1), $this->period('sun-1', 1, 1)],
            'assignments' => [$this->assignment('a', 'class-a', 'teacher-x')], 'rooms' => [],
            'unavailable' => [['teacher_user_id' => 'teacher-x', 'period_id' => 'sat-1']],
        ]);
        $this->assertTrue($result['feasible']);
        $this->assertSame('sun-1', $result['entries'][0]['period_id']);
    }

    public function test_room_conflicts_and_capacity_are_hard_constraints(): void
    {
        $assignments = [$this->assignment('a', 'class-a', 'teacher-x'), $this->assignment('b', 'class-b', 'teacher-y')];
        foreach ($assignments as &$assignment) {
            $assignment['required_room_type'] = 'lab';
        }
        unset($assignment);
        $onlyRoom = [['id' => 'lab-1', 'room_type' => 'lab', 'active' => true, 'capacity' => 40]];
        $roomConflict = app(TimetableGenerator::class)->generate(['periods' => [$this->period('sat-1', 0, 1)], 'assignments' => $assignments, 'rooms' => $onlyRoom, 'unavailable' => [], 'class_sizes' => []]);
        $this->assertFalse($roomConflict['feasible']);

        $capacityFailure = app(TimetableGenerator::class)->generate(['periods' => [$this->period('sat-1', 0, 1)], 'assignments' => [$assignments[0]], 'rooms' => $onlyRoom, 'unavailable' => [], 'class_sizes' => ['class-a' => 41]]);
        $this->assertFalse($capacityFailure['feasible']);
    }

    public function test_soft_teacher_time_preference_influences_the_selected_slot(): void
    {
        $result = app(TimetableGenerator::class)->generate([
            'periods' => [$this->period('sat-1', 0, 1), $this->period('sun-1', 1, 1)],
            'assignments' => [$this->assignment('a', 'class-a', 'teacher-x')], 'rooms' => [], 'unavailable' => [], 'class_sizes' => [],
            'preferences' => [['teacher_user_id' => 'teacher-x', 'period_id' => 'sun-1', 'preference_score' => 2]],
        ]);
        $this->assertTrue($result['feasible']);
        $this->assertSame('sun-1', $result['entries'][0]['period_id']);
    }

    public function test_same_subject_daily_limit_applies_across_assignment_rows(): void
    {
        $first = $this->assignment('a', 'class-a', 'teacher-x');
        $second = $this->assignment('b', 'class-a', 'teacher-y');
        $result = app(TimetableGenerator::class)->generate([
            'periods' => [$this->period('sat-1', 0, 1), $this->period('sun-1', 1, 1)],
            'assignments' => [$first, $second], 'rooms' => [], 'unavailable' => [],
        ]);
        $this->assertTrue($result['feasible']);
        $days = array_map(fn ($entry) => $entry['period_id'], $result['entries']);
        $this->assertCount(2, array_unique($days));
    }

    public function test_fixed_class_rooms_are_reserved_and_capacity_checked(): void
    {
        $periods = [$this->period('sat-1', 0, 1)];
        $rooms = [['id' => 'room-a', 'room_type' => 'classroom', 'active' => true, 'capacity' => 35]];
        $assignments = [$this->assignment('a', 'class-a', 'teacher-x'), $this->assignment('b', 'class-b', 'teacher-y')];
        $conflict = app(TimetableGenerator::class)->generate(['periods' => $periods, 'assignments' => $assignments, 'rooms' => $rooms, 'class_sizes' => [], 'classroom_rooms' => ['class-a' => 'room-a', 'class-b' => 'room-a'], 'unavailable' => []]);
        $this->assertFalse($conflict['feasible']);

        $capacity = app(TimetableGenerator::class)->generate(['periods' => $periods, 'assignments' => [$assignments[0]], 'rooms' => $rooms, 'class_sizes' => ['class-a' => 36], 'classroom_rooms' => ['class-a' => 'room-a'], 'unavailable' => []]);
        $this->assertFalse($capacity['feasible']);
    }

    public function test_fixed_class_room_must_also_satisfy_a_lesson_room_type(): void
    {
        $assignment = $this->assignment('a', 'class-a', 'teacher-x');
        $assignment['required_room_type'] = 'lab';
        $periods = [$this->period('sat-1', 0, 1)];
        $input = ['periods' => $periods, 'assignments' => [$assignment], 'class_sizes' => [], 'classroom_rooms' => ['class-a' => 'room-a'], 'unavailable' => []];

        $input['rooms'] = [['id' => 'room-a', 'room_type' => 'classroom', 'active' => true]];
        $this->assertFalse(app(TimetableGenerator::class)->generate($input)['feasible']);

        $input['rooms'] = [['id' => 'room-a', 'room_type' => 'lab', 'active' => true]];
        $result = app(TimetableGenerator::class)->generate($input);
        $this->assertTrue($result['feasible']);
        $this->assertSame('room-a', $result['entries'][0]['room_id']);
    }

    public function test_teacher_weekly_and_daily_work_limits_are_hard_constraints(): void
    {
        $result = app(TimetableGenerator::class)->generate([
            'periods' => [$this->period('sat-1', 0, 1), $this->period('sun-1', 1, 1)],
            'assignments' => [$this->assignment('a', 'class-a', 'teacher-x'), $this->assignment('b', 'class-b', 'teacher-x')],
            'rooms' => [], 'unavailable' => [], 'teacher_limits' => [['teacher_user_id' => 'teacher-x', 'max_weekly_sessions' => 1, 'max_daily_sessions' => 1]],
        ]);
        $this->assertFalse($result['feasible']);
        $this->assertStringContainsString('سقف هفتگی', $result['diagnostics'][0]);
    }

    public function test_infeasible_weekly_load_returns_diagnostics_instead_of_partial_schedule(): void
    {
        $result = app(TimetableGenerator::class)->generate([
            'periods' => [$this->period('sat-1', 0, 1)],
            'assignments' => [$this->assignment('a', 'class-a', 'teacher-x', 2)], 'rooms' => [], 'unavailable' => [],
        ]);
        $this->assertFalse($result['feasible']);
        $this->assertSame([], $result['entries']);
        $this->assertNotEmpty($result['diagnostics']);
    }
}
