<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\AuditLogger;
use App\Services\StudentAccessScope;
use App\Services\TimetableGenerator;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;

class TimetableController extends Controller
{
    private function managerScope(Request $request): array
    {
        $organization = $request->attributes->get('organization');
        $membership = $request->attributes->get('membership');
        $user = $request->user();
        $allowed = $user->is_platform_admin
            || in_array($membership?->role_key, ['organization_admin', 'school_manager'], true)
            || ($membership?->hasPermission('timetable.manage') ?? false);
        abort_unless($allowed, 403, 'مجوز مدیریت برنامهٔ هفتگی را ندارید.');

        return [$organization, $user];
    }

    /** Published timetable visibility is role-scoped. */
    public function current(Request $request)
    {
        $organization = $request->attributes->get('organization');
        $membership = $request->attributes->get('membership');
        $user = $request->user();
        $filters = Validator::make($request->query(), ['academic_year' => 'sometimes|string|max:20'])->validate();
        $role = $membership?->role_key;
        $manager = $user->is_platform_admin
            || in_array($role, ['organization_admin', 'school_manager'], true)
            || ($membership?->hasPermission('timetable.manage') ?? false);
        abort_unless($manager || in_array($role, ['teacher', 'student', 'guardian'], true), 403, 'مجوز مشاهدهٔ برنامهٔ هفتگی را ندارید.');

        $runQuery = DB::table('timetable_runs')->where('organization_id', $organization->id)->where('status', 'published');
        if (! empty($filters['academic_year'])) {
            $runQuery->where('academic_year', $filters['academic_year']);
        }
        $run = $runQuery->orderByDesc('published_at')->first();
        if (! $run) {
            return response()->json(['run' => null, 'data' => []]);
        }

        $query = DB::table('timetable_entries as e')
            ->join('timetable_periods as p', 'p.id', '=', 'e.timetable_period_id')
            ->join('users as u', 'u.id', '=', 'e.teacher_user_id')
            ->join('classrooms as c', 'c.id', '=', 'e.classroom_id')
            ->join('teaching_assignments as a', 'a.id', '=', 'e.teaching_assignment_id')
            ->leftJoin('timetable_rooms as r', 'r.id', '=', 'e.room_id')
            ->where('e.organization_id', $organization->id)->where('e.timetable_run_id', $run->id);
        if (! $manager && $role === 'teacher') {
            $query->where('e.teacher_user_id', $user->id);
        }
        if (! $manager && in_array($role, ['student', 'guardian'], true)) {
            $studentIds = app(StudentAccessScope::class)->forActiveRole($organization->id, $user, $membership)->pluck('id');
            $classroomIds = DB::table('student_enrollments')->where('organization_id', $organization->id)
                ->where('academic_year', $run->academic_year)->where('status', 'active')->whereIn('student_id', $studentIds)
                ->pluck('classroom_id')->unique()->values();
            if ($classroomIds->isEmpty()) {
                return response()->json(['run' => $run, 'data' => []]);
            }
            $query->whereIn('e.classroom_id', $classroomIds);
        }
        $data = $query->select('e.id', 'e.classroom_id', 'e.teacher_user_id', 'p.day_of_week', 'p.period_number', 'p.starts_at', 'p.ends_at', 'a.subject', 'u.name as teacher_name', 'c.grade', 'c.field_of_study', 'c.section_name', 'r.name as room_name')
            ->orderBy('p.day_of_week')->orderBy('p.period_number')->get();

        return response()->json(['run' => $run, 'data' => $data]);
    }

    public function config(Request $request)
    {
        [$organization] = $this->managerScope($request);
        $year = Validator::make($request->query(), ['academic_year' => 'required|string|max:20'])->validate()['academic_year'];
        $version = (int) (DB::table('timetable_periods')->where('organization_id', $organization->id)->where('academic_year', $year)->max('config_version') ?? 0);
        if ($version === 0) {
            return response()->json(['config_version' => 0, 'periods' => [], 'rooms' => [], 'availability' => [], 'preferences' => [], 'teacher_limits' => [], 'classroom_rooms' => [], 'assignments' => [], 'classrooms' => $this->classroomOptions($organization->id, $year), 'teachers' => $this->teacherOptions($organization->id)]);
        }

        return response()->json([
            'config_version' => $version,
            'periods' => DB::table('timetable_periods')->where('organization_id', $organization->id)->where('academic_year', $year)->where('config_version', $version)->orderBy('day_of_week')->orderBy('period_number')->get(),
            'rooms' => DB::table('timetable_rooms')->where('organization_id', $organization->id)->where('academic_year', $year)->where('config_version', $version)->orderBy('name')->get(),
            'classroom_rooms' => DB::table('classroom_timetable_rooms')->where('organization_id', $organization->id)->where('academic_year', $year)->where('config_version', $version)->get(['classroom_id', 'room_id']),
            'availability' => DB::table('teacher_availabilities as a')->join('timetable_periods as p', 'p.id', '=', 'a.timetable_period_id')->where('a.organization_id', $organization->id)->where('a.academic_year', $year)->where('a.config_version', $version)->select('a.teacher_user_id', 'p.day_of_week', 'p.period_number')->get(),
            'preferences' => DB::table('teacher_timetable_preferences as t')->join('timetable_periods as p', 'p.id', '=', 't.timetable_period_id')->where('t.organization_id', $organization->id)->where('t.academic_year', $year)->where('t.config_version', $version)->select('t.teacher_user_id', 'p.day_of_week', 'p.period_number', 't.preference_score')->get(),
            'teacher_limits' => DB::table('teacher_timetable_limits')->where('organization_id', $organization->id)->where('academic_year', $year)->where('config_version', $version)->get(),
            'assignments' => DB::table('teaching_assignments as a')->join('classrooms as c', 'c.id', '=', 'a.classroom_id')->join('users as u', 'u.id', '=', 'a.teacher_user_id')->where('a.organization_id', $organization->id)->where('a.academic_year', $year)->where('a.config_version', $version)->where('a.active', true)->select('a.*', 'c.grade', 'c.field_of_study', 'c.section_name', 'u.name as teacher_name')->orderBy('c.grade')->orderBy('c.section_name')->orderBy('a.subject')->get(),
            'classrooms' => $this->classroomOptions($organization->id, $year),
            'teachers' => $this->teacherOptions($organization->id),
        ]);
    }

    private function classroomOptions(string $organizationId, string $year)
    {
        return DB::table('classrooms')->where('organization_id', $organizationId)->where('academic_year', $year)->where('status', 'active')->orderBy('grade')->orderBy('section_name')->get(['id', 'grade', 'field_of_study', 'section_name', 'academic_year']);
    }

    private function teacherOptions(string $organizationId)
    {
        return DB::table('organization_memberships as m')->join('users as u', 'u.id', '=', 'm.user_id')->where('u.status', 'active')
            ->where('m.organization_id', $organizationId)->where('m.role_key', 'teacher')->where('m.status', 'active')
            ->where(fn ($q) => $q->whereNull('m.starts_at')->orWhere('m.starts_at', '<=', now()))
            ->where(fn ($q) => $q->whereNull('m.ends_at')->orWhere('m.ends_at', '>=', now()))
            ->orderBy('u.name')->get(['u.id', 'u.name']);
    }

    /** Saving creates an immutable input version; old schedules remain reproducible and auditable. */
    public function saveConfig(Request $request, AuditLogger $audit)
    {
        [$organization] = $this->managerScope($request);
        $v = Validator::make($request->all(), [
            'academic_year' => 'required|string|max:20',
            'periods' => 'required|array|min:1|max:70',
            'periods.*.day_of_week' => 'required|integer|between:0,6',
            'periods.*.period_number' => 'required|integer|between:1,15',
            'periods.*.label' => 'nullable|string|max:40',
            'periods.*.starts_at' => 'required|date_format:H:i',
            'periods.*.ends_at' => 'required|date_format:H:i|after:periods.*.starts_at',
            'periods.*.is_teaching' => 'sometimes|boolean',
            'rooms' => 'sometimes|array|max:150',
            'rooms.*.id' => 'nullable|string|max:26',
            'rooms.*.client_id' => 'nullable|string|max:64',
            'rooms.*.name' => 'required|string|max:100',
            'rooms.*.room_type' => 'required|string|max:80',
            'rooms.*.capacity' => 'nullable|integer|min:1|max:10000',
            'rooms.*.active' => 'sometimes|boolean',
            'classroom_rooms' => 'sometimes|array|max:2000',
            'classroom_rooms.*.classroom_id' => 'required|string|exists:classrooms,id',
            'classroom_rooms.*.room_key' => 'required|string|max:64',
            'availability' => 'sometimes|array|max:5000',
            'availability.*.teacher_user_id' => 'required|string|exists:users,id',
            'availability.*.day_of_week' => 'required|integer|between:0,6',
            'availability.*.period_number' => 'required|integer|between:1,15',
            'preferences' => 'sometimes|array|max:5000',
            'preferences.*.teacher_user_id' => 'required|string|exists:users,id',
            'preferences.*.day_of_week' => 'required|integer|between:0,6',
            'preferences.*.period_number' => 'required|integer|between:1,15',
            'preferences.*.score' => 'required|integer|between:-2,2|not_in:0',
            'teacher_limits' => 'sometimes|array|max:500',
            'teacher_limits.*.teacher_user_id' => 'required|string|exists:users,id',
            'teacher_limits.*.max_weekly_sessions' => 'nullable|integer|between:1,70',
            'teacher_limits.*.max_daily_sessions' => 'nullable|integer|between:1,15',
            'assignments' => 'sometimes|array|max:2000',
            'assignments.*.id' => 'nullable|string|max:26',
            'assignments.*.classroom_id' => 'required|string|exists:classrooms,id',
            'assignments.*.teacher_user_id' => 'required|string|exists:users,id',
            'assignments.*.subject' => 'required|string|max:120',
            'assignments.*.weekly_sessions' => 'required|integer|between:1,35',
            'assignments.*.max_per_day' => 'sometimes|integer|between:1,10',
            'assignments.*.required_room_type' => 'nullable|string|max:80',
            'assignments.*.difficulty' => 'sometimes|integer|between:1,5',
        ])->validate();

        $year = $v['academic_year'];
        $periodKeys = collect($v['periods'])->map(fn ($p) => $p['day_of_week'].'|'.$p['period_number']);
        abort_if($periodKeys->unique()->count() !== $periodKeys->count(), 422, 'شمارهٔ زنگ در یک روز نباید تکراری باشد.');
        $availabilityKeys = collect($v['availability'] ?? [])->map(fn ($item) => $item['teacher_user_id'].'|'.$item['day_of_week'].'|'.$item['period_number']);
        abort_if($availabilityKeys->unique()->count() !== $availabilityKeys->count(), 422, 'عدم‌دسترسی یک معلم و زنگ نباید تکراری ثبت شود.');
        $preferenceKeys = collect($v['preferences'] ?? [])->map(fn ($item) => $item['teacher_user_id'].'|'.$item['day_of_week'].'|'.$item['period_number']);
        abort_if($preferenceKeys->unique()->count() !== $preferenceKeys->count(), 422, 'ترجیح یک معلم و زنگ نباید تکراری ثبت شود.');
        $teacherLimitIds = collect($v['teacher_limits'] ?? [])->pluck('teacher_user_id');
        abort_if($teacherLimitIds->unique()->count() !== $teacherLimitIds->count(), 422, 'سقف کاری هر معلم فقط یک‌بار قابل تنظیم است.');
        $roomNames = collect($v['rooms'] ?? [])->map(fn ($room) => mb_strtolower(trim($room['name'])));
        abort_if($roomNames->unique()->count() !== $roomNames->count(), 422, 'نام فضاها باید در یک نسخه یکتا باشد.');
        $rawRoomKeys = collect($v['rooms'] ?? [])->flatMap(fn ($room) => array_filter([$room['id'] ?? null, $room['client_id'] ?? null]));
        abort_if($rawRoomKeys->unique()->count() !== $rawRoomKeys->count(), 422, 'شناسهٔ اتاق‌ها در ورودی تکراری است.');
        $roomKeys = $rawRoomKeys->unique();
        $homeRoomClassIds = collect($v['classroom_rooms'] ?? [])->pluck('classroom_id');
        abort_if($homeRoomClassIds->unique()->count() !== $homeRoomClassIds->count(), 422, 'برای هر کلاس فقط یک اتاق ثابت تعیین کنید.');
        foreach ($v['classroom_rooms'] ?? [] as $mapping) {
            abort_unless($roomKeys->contains($mapping['room_key']), 422, 'اتاق ثابت کلاس باید در همین نسخه تعریف شده باشد.');
            $selectedRoom = collect($v['rooms'] ?? [])->first(fn ($room) => ($room['id'] ?? null) === $mapping['room_key'] || ($room['client_id'] ?? null) === $mapping['room_key']);
            abort_unless($selectedRoom && ($selectedRoom['active'] ?? true), 422, 'اتاق ثابت کلاس فعال نیست.');
        }
        foreach ($v['periods'] as $period) {
            abort_if($period['ends_at'] <= $period['starts_at'], 422, 'پایان هر زنگ باید پس از زمان شروع آن باشد.');
        }
        $periodsByDay = collect($v['periods'])->groupBy('day_of_week');
        foreach ($periodsByDay as $dayPeriods) {
            $sorted = $dayPeriods->sortBy('starts_at')->values();
            for ($i = 1; $i < $sorted->count(); $i++) {
                abort_if($sorted[$i - 1]['ends_at'] > $sorted[$i]['starts_at'], 422, 'زمان دو زنگ در یک روز هم‌پوشانی دارد.');
            }
        }
        $teachingPeriodKeys = collect($v['periods'])->filter(fn ($p) => $p['is_teaching'] ?? true)->map(fn ($p) => $p['day_of_week'].'|'.$p['period_number'])->all();
        foreach ($v['preferences'] ?? [] as $preference) {
            abort_unless(in_array($preference['day_of_week'].'|'.$preference['period_number'], $teachingPeriodKeys, true), 422, 'ترجیح زمانی فقط برای زنگ آموزشی مجاز است.');
        }

        $classIds = collect($v['assignments'] ?? [])->pluck('classroom_id')->merge($homeRoomClassIds)->unique();
        abort_if(DB::table('classrooms')->where('organization_id', $organization->id)->where('academic_year', $year)->where('status', 'active')->whereIn('id', $classIds)->count() !== $classIds->count(), 422, 'یکی از کلاس‌ها فعال یا متعلق به این سال تحصیلی نیست.');
        $teacherIds = collect($v['assignments'] ?? [])->pluck('teacher_user_id')
            ->merge(collect($v['availability'] ?? [])->pluck('teacher_user_id'))
            ->merge(collect($v['preferences'] ?? [])->pluck('teacher_user_id'))
            ->merge(collect($v['teacher_limits'] ?? [])->pluck('teacher_user_id'))->unique();
        $activeTeachers = DB::table('organization_memberships as m')->join('users as u', 'u.id', '=', 'm.user_id')->where('u.status', 'active')->where('m.organization_id', $organization->id)->where('m.role_key', 'teacher')->where('m.status', 'active')
            ->where(fn ($q) => $q->whereNull('m.starts_at')->orWhere('m.starts_at', '<=', now()))
            ->where(fn ($q) => $q->whereNull('m.ends_at')->orWhere('m.ends_at', '>=', now()))
            ->whereIn('m.user_id', $teacherIds)->distinct()->count('m.user_id');
        abort_if($activeTeachers !== $teacherIds->count(), 422, 'همهٔ معلمان انتخاب‌شده عضو فعال همین مدرسه نیستند.');

        $savedVersion = 0;
        DB::transaction(function () use ($organization, $year, $v, &$savedVersion, $audit) {
            DB::table('organizations')->where('id', $organization->id)->lockForUpdate()->first();
            $savedVersion = ((int) (DB::table('timetable_periods')->where('organization_id', $organization->id)->where('academic_year', $year)->max('config_version') ?? 0)) + 1;
            $periodIds = [];
            foreach ($v['periods'] as $period) {
                $id = (string) Str::ulid();
                $periodIds[$period['day_of_week'].'|'.$period['period_number']] = $id;
                DB::table('timetable_periods')->insert(['id' => $id, 'organization_id' => $organization->id, 'academic_year' => $year, 'config_version' => $savedVersion, 'day_of_week' => $period['day_of_week'], 'period_number' => $period['period_number'], 'label' => $period['label'] ?? null, 'starts_at' => $period['starts_at'], 'ends_at' => $period['ends_at'], 'is_teaching' => $period['is_teaching'] ?? true, 'created_at' => now(), 'updated_at' => now()]);
            }
            $roomIdMap = [];
            foreach ($v['rooms'] ?? [] as $room) {
                $newRoomId = (string) Str::ulid();
                DB::table('timetable_rooms')->insert(['id' => $newRoomId, 'organization_id' => $organization->id, 'academic_year' => $year, 'config_version' => $savedVersion, 'name' => trim($room['name']), 'room_type' => trim($room['room_type']), 'capacity' => $room['capacity'] ?? null, 'active' => $room['active'] ?? true, 'created_at' => now(), 'updated_at' => now()]);
                if (! empty($room['id'])) {
                    $roomIdMap[$room['id']] = $newRoomId;
                }
                if (! empty($room['client_id'])) {
                    $roomIdMap[$room['client_id']] = $newRoomId;
                }
            }
            foreach ($v['classroom_rooms'] ?? [] as $mapping) {
                $newRoomId = $roomIdMap[$mapping['room_key']] ?? null;
                abort_unless($newRoomId, 422, 'اتاق ثابت انتخاب‌شده برای کلاس یافت نشد.');
                DB::table('classroom_timetable_rooms')->insert(['id' => (string) Str::ulid(), 'organization_id' => $organization->id, 'academic_year' => $year, 'config_version' => $savedVersion, 'classroom_id' => $mapping['classroom_id'], 'room_id' => $newRoomId, 'created_at' => now(), 'updated_at' => now()]);
            }
            foreach ($v['availability'] ?? [] as $item) {
                $periodId = $periodIds[$item['day_of_week'].'|'.$item['period_number']] ?? null;
                abort_unless($periodId, 422, 'زنگ انتخاب‌شده برای عدم‌دسترسی معتبر نیست.');
                DB::table('teacher_availabilities')->insert(['id' => (string) Str::ulid(), 'organization_id' => $organization->id, 'academic_year' => $year, 'config_version' => $savedVersion, 'teacher_user_id' => $item['teacher_user_id'], 'timetable_period_id' => $periodId, 'created_at' => now(), 'updated_at' => now()]);
            }
            foreach ($v['preferences'] ?? [] as $item) {
                $periodId = $periodIds[$item['day_of_week'].'|'.$item['period_number']] ?? null;
                abort_unless($periodId, 422, 'زنگ انتخاب‌شده برای ترجیح معلم معتبر نیست.');
                DB::table('teacher_timetable_preferences')->insert(['id' => (string) Str::ulid(), 'organization_id' => $organization->id, 'academic_year' => $year, 'config_version' => $savedVersion, 'teacher_user_id' => $item['teacher_user_id'], 'timetable_period_id' => $periodId, 'preference_score' => $item['score'], 'created_at' => now(), 'updated_at' => now()]);
            }
            foreach ($v['teacher_limits'] ?? [] as $limit) {
                if (($limit['max_weekly_sessions'] ?? null) === null && ($limit['max_daily_sessions'] ?? null) === null) {
                    continue;
                }
                DB::table('teacher_timetable_limits')->insert(['id' => (string) Str::ulid(), 'organization_id' => $organization->id, 'academic_year' => $year, 'config_version' => $savedVersion, 'teacher_user_id' => $limit['teacher_user_id'], 'max_weekly_sessions' => $limit['max_weekly_sessions'] ?? null, 'max_daily_sessions' => $limit['max_daily_sessions'] ?? null, 'created_at' => now(), 'updated_at' => now()]);
            }
            foreach ($v['assignments'] ?? [] as $assignment) {
                DB::table('teaching_assignments')->insert(['id' => (string) Str::ulid(), 'organization_id' => $organization->id, 'academic_year' => $year, 'config_version' => $savedVersion, 'classroom_id' => $assignment['classroom_id'], 'teacher_user_id' => $assignment['teacher_user_id'], 'subject' => trim($assignment['subject']), 'weekly_sessions' => $assignment['weekly_sessions'], 'max_per_day' => $assignment['max_per_day'] ?? 1, 'required_room_type' => ! empty($assignment['required_room_type']) ? trim($assignment['required_room_type']) : null, 'difficulty' => $assignment['difficulty'] ?? 3, 'active' => true, 'created_at' => now(), 'updated_at' => now()]);
            }
            $audit->record('timetable.configuration_version_created', $organization->id, null, ['academic_year' => $year, 'config_version' => $savedVersion, 'period_count' => count($v['periods']), 'room_count' => count($v['rooms'] ?? []), 'assignment_count' => count($v['assignments'] ?? []), 'teacher_limit_count' => count($v['teacher_limits'] ?? [])]);
        }, 3);

        return response()->json(['message' => 'نسخهٔ جدید ورودی‌های سال تحصیلی ذخیره شد.', 'academic_year' => $year, 'config_version' => $savedVersion]);
    }

    public function runs(Request $request)
    {
        [$organization] = $this->managerScope($request);
        $year = Validator::make($request->query(), ['academic_year' => 'required|string|max:20'])->validate()['academic_year'];

        return response()->json(['data' => DB::table('timetable_runs')->where('organization_id', $organization->id)->where('academic_year', $year)->orderByDesc('config_version')->orderByDesc('objective_score')->orderByDesc('created_at')->get()]);
    }

    public function generate(Request $request, TimetableGenerator $generator, AuditLogger $audit)
    {
        [$organization, $user] = $this->managerScope($request);
        $year = Validator::make($request->all(), ['academic_year' => 'required|string|max:20'])->validate()['academic_year'];
        $version = (int) (DB::table('timetable_periods')->where('organization_id', $organization->id)->where('academic_year', $year)->max('config_version') ?? 0);
        abort_if($version === 0, 422, 'ابتدا تنظیمات برنامه‌ریزی این سال تحصیلی را ذخیره کنید.');
        $periods = DB::table('timetable_periods')->where('organization_id', $organization->id)->where('academic_year', $year)->where('config_version', $version)->orderBy('day_of_week')->orderBy('period_number')->get()->map(fn ($row) => (array) $row)->all();
        $assignments = DB::table('teaching_assignments')->where('organization_id', $organization->id)->where('academic_year', $year)->where('config_version', $version)->where('active', true)->get()->map(fn ($row) => (array) $row)->all();
        abort_if(! $periods || ! $assignments, 422, 'پیش از تولید، زنگ‌های آموزشی و تخصیص درس/کلاس/معلم را کامل کنید.');
        $assignedClassIds = collect($assignments)->pluck('classroom_id')->unique();
        $activeClassCount = DB::table('classrooms')->where('organization_id', $organization->id)->where('academic_year', $year)->where('status', 'active')->whereIn('id', $assignedClassIds)->count();
        abort_if($activeClassCount !== $assignedClassIds->count(), 422, 'یکی از کلاس‌های تخصیص‌یافته دیگر فعال نیست. ورودی‌های برنامه را در نسخهٔ جدید اصلاح کنید.');
        $assignedTeacherIds = collect($assignments)->pluck('teacher_user_id')->unique();
        $activeTeacherCount = DB::table('organization_memberships as m')->join('users as u', 'u.id', '=', 'm.user_id')->where('u.status', 'active')->where('m.organization_id', $organization->id)->where('m.role_key', 'teacher')->where('m.status', 'active')->where(fn ($q) => $q->whereNull('m.starts_at')->orWhere('m.starts_at', '<=', now()))->where(fn ($q) => $q->whereNull('m.ends_at')->orWhere('m.ends_at', '>=', now()))->whereIn('m.user_id', $assignedTeacherIds)->distinct()->count('m.user_id');
        abort_if($activeTeacherCount !== $assignedTeacherIds->count(), 422, 'یکی از معلمان تخصیص‌یافته دیگر عضو فعال مدرسه نیست.');
        $rooms = DB::table('timetable_rooms')->where('organization_id', $organization->id)->where('academic_year', $year)->where('config_version', $version)->where('active', true)->get()->map(fn ($row) => (array) $row)->all();
        $classroomRooms = DB::table('classroom_timetable_rooms')->where('organization_id', $organization->id)->where('academic_year', $year)->where('config_version', $version)->pluck('room_id', 'classroom_id')->all();
        $classSizes = DB::table('student_enrollments')->where('organization_id', $organization->id)->where('academic_year', $year)->where('status', 'active')->groupBy('classroom_id')->selectRaw('classroom_id, COUNT(DISTINCT student_id) as student_count')->pluck('student_count', 'classroom_id')->all();
        $unavailable = DB::table('teacher_availabilities')->where('organization_id', $organization->id)->where('academic_year', $year)->where('config_version', $version)->get()->map(fn ($row) => ['teacher_user_id' => $row->teacher_user_id, 'period_id' => $row->timetable_period_id])->all();
        $preferences = DB::table('teacher_timetable_preferences')->where('organization_id', $organization->id)->where('academic_year', $year)->where('config_version', $version)->get()->map(fn ($row) => ['teacher_user_id' => $row->teacher_user_id, 'period_id' => $row->timetable_period_id, 'preference_score' => (int) $row->preference_score])->all();
        $teacherLimits = DB::table('teacher_timetable_limits')->where('organization_id', $organization->id)->where('academic_year', $year)->where('config_version', $version)->get()->map(fn ($row) => ['teacher_user_id' => $row->teacher_user_id, 'max_weekly_sessions' => $row->max_weekly_sessions === null ? null : (int) $row->max_weekly_sessions, 'max_daily_sessions' => $row->max_daily_sessions === null ? null : (int) $row->max_daily_sessions])->all();
        $input = ['config_version' => $version, 'periods' => $periods, 'assignments' => $assignments, 'rooms' => $rooms, 'classroom_rooms' => $classroomRooms, 'class_sizes' => $classSizes, 'unavailable' => $unavailable, 'preferences' => $preferences, 'teacher_limits' => $teacherLimits];

        $scenarios = [];
        $signatures = [];
        $failure = null;
        for ($number = 1; $number <= 3; $number++) {
            $result = $generator->generate($input, 100000, random_int(1, 2147483647));
            if (! $result['feasible']) {
                $failure ??= $result;

                continue;
            }
            $signatureEntries = array_map(fn ($entry) => [$entry['teaching_assignment_id'], $entry['period_id'], $entry['room_id'] ?? ''], $result['entries']);
            usort($signatureEntries, fn ($left, $right) => $left <=> $right);
            $signature = hash('sha256', json_encode($signatureEntries));
            if (isset($signatures[$signature])) {
                continue;
            }
            $signatures[$signature] = true;
            $scenarios[] = ['number' => $number, 'result' => $result];
        }
        if (! $scenarios) {
            $scenarios[] = ['number' => 1, 'result' => $failure ?? ['feasible' => false, 'entries' => [], 'score' => 0, 'nodes' => 0, 'diagnostics' => ['هیچ سناریوی معتبر تولید نشد.']]];
        }
        usort($scenarios, fn ($left, $right) => $left['result']['score'] <=> $right['result']['score']);
        $runIds = [];
        DB::transaction(function () use ($organization, $user, $year, $version, $input, $scenarios, &$runIds, $audit) {
            DB::table('organizations')->where('id', $organization->id)->lockForUpdate()->first();
            $latestVersion = (int) (DB::table('timetable_periods')->where('organization_id', $organization->id)->where('academic_year', $year)->max('config_version') ?? 0);
            abort_if($latestVersion !== $version, 409, 'ورودی‌ها هنگام تولید تغییر کرده‌اند؛ دوباره تلاش کنید.');
            foreach ($scenarios as $rank => $scenario) {
                $result = $scenario['result'];
                $runId = (string) Str::ulid();
                $runIds[] = $runId;
                $label = $result['feasible'] ? 'سناریوی '.$scenario['number'].' · امتیاز '.$result['score'] : 'ناسازگاری ورودی‌ها';
                DB::table('timetable_runs')->insert(['id' => $runId, 'organization_id' => $organization->id, 'academic_year' => $year, 'config_version' => $version, 'created_by' => $user->id, 'status' => $result['feasible'] ? 'draft' : 'infeasible', 'scenario_number' => $scenario['number'], 'scenario_label' => $label, 'objective_score' => $result['score'], 'solver_nodes' => $result['nodes'], 'input_hash' => hash('sha256', json_encode($input)), 'diagnostics' => json_encode($result['diagnostics'], JSON_UNESCAPED_UNICODE), 'generated_at' => now(), 'created_at' => now(), 'updated_at' => now()]);
                foreach ($result['entries'] as $entry) {
                    DB::table('timetable_entries')->insert(['id' => (string) Str::ulid(), 'organization_id' => $organization->id, 'timetable_run_id' => $runId, 'teaching_assignment_id' => $entry['teaching_assignment_id'], 'classroom_id' => $entry['classroom_id'], 'teacher_user_id' => $entry['teacher_user_id'], 'timetable_period_id' => $entry['period_id'], 'room_id' => $entry['room_id'], 'session_number' => $entry['session_number'], 'created_at' => now(), 'updated_at' => now()]);
                }
            }
            $audit->record('timetable.scenarios_generated', $organization->id, null, ['academic_year' => $year, 'config_version' => $version, 'scenario_count' => count($runIds), 'feasible_count' => count(array_filter($scenarios, fn ($scenario) => $scenario['result']['feasible']))]);
        }, 3);
        $runs = DB::table('timetable_runs')->whereIn('id', $runIds)->orderByDesc('objective_score')->get();
        $best = $runs->first();

        return response()->json(['run' => $best, 'entries' => $best && $best->status === 'draft' ? $this->entries($organization->id, $best->id) : [], 'runs' => $runs, 'diagnostics' => $best ? json_decode($best->diagnostics, true) : []], $best && $best->status === 'draft' ? 201 : 422);
    }

    public function show(Request $request, string $run)
    {
        [$organization] = $this->managerScope($request);
        $record = DB::table('timetable_runs')->where('organization_id', $organization->id)->where('id', $run)->first();
        abort_unless($record, 404);

        return response()->json(['run' => $record, 'entries' => $this->entries($organization->id, $run)]);
    }

    public function updateEntry(Request $request, string $run, string $entry, AuditLogger $audit)
    {
        [$organization] = $this->managerScope($request);
        $v = Validator::make($request->all(), ['timetable_period_id' => 'required|string', 'room_id' => 'nullable|string'])->validate();

        return DB::transaction(function () use ($organization, $run, $entry, $v, $audit) {
            DB::table('organizations')->where('id', $organization->id)->lockForUpdate()->first();
            $record = DB::table('timetable_runs')->where('organization_id', $organization->id)->where('id', $run)->lockForUpdate()->first();
            abort_unless($record, 404);
            abort_if($record->status !== 'draft', 409, 'فقط پیش‌نویس قابل ویرایش است.');
            $latestVersion = (int) (DB::table('timetable_periods')->where('organization_id', $organization->id)->where('academic_year', $record->academic_year)->max('config_version') ?? 0);
            abort_if($latestVersion !== (int) $record->config_version, 409, 'این پیش‌نویس متعلق به ورودی قدیمی است و فقط برای بازبینی نگهداری می‌شود.');
            $row = DB::table('timetable_entries as e')->join('teaching_assignments as a', 'a.id', '=', 'e.teaching_assignment_id')->where('e.organization_id', $organization->id)->where('e.timetable_run_id', $run)->where('e.id', $entry)->select('e.*', 'a.subject', 'a.required_room_type')->first();
            abort_unless($row, 404);
            $period = DB::table('timetable_periods')->where('organization_id', $organization->id)->where('academic_year', $record->academic_year)->where('config_version', $record->config_version)->where('id', $v['timetable_period_id'])->where('is_teaching', true)->first();
            abort_unless($period, 422, 'زنگ انتخاب‌شده معتبر یا آموزشی نیست.');
            abort_if(DB::table('teacher_availabilities')->where('organization_id', $organization->id)->where('academic_year', $record->academic_year)->where('config_version', $record->config_version)->where('teacher_user_id', $row->teacher_user_id)->where('timetable_period_id', $period->id)->exists(), 422, 'معلم در این زنگ در دسترس نیست.');
            $dailyCount = DB::table('timetable_entries as e')->join('teaching_assignments as a', 'a.id', '=', 'e.teaching_assignment_id')->join('timetable_periods as p', 'p.id', '=', 'e.timetable_period_id')->where('e.timetable_run_id', $run)->where('e.classroom_id', $row->classroom_id)->where('p.day_of_week', $period->day_of_week)->where('e.id', '!=', $entry)->whereRaw('LOWER(TRIM(a.subject)) = ?', [mb_strtolower(trim($row->subject))])->count();
            $dailyLimit = DB::table('teaching_assignments')->where('organization_id', $organization->id)->where('academic_year', $record->academic_year)->where('config_version', $record->config_version)->where('classroom_id', $row->classroom_id)->whereRaw('LOWER(TRIM(subject)) = ?', [mb_strtolower(trim($row->subject))])->min('max_per_day');
            abort_if($dailyCount >= (int) ($dailyLimit ?? 1), 422, 'سقف جلسات این درس در روز انتخاب‌شده تکمیل است.');
            $teacherDailyCount = DB::table('timetable_entries as e')->join('timetable_periods as p', 'p.id', '=', 'e.timetable_period_id')->where('e.timetable_run_id', $run)->where('e.teacher_user_id', $row->teacher_user_id)->where('p.day_of_week', $period->day_of_week)->where('e.id', '!=', $entry)->count();
            $teacherDailyLimit = DB::table('teacher_timetable_limits')->where('organization_id', $organization->id)->where('academic_year', $record->academic_year)->where('config_version', $record->config_version)->where('teacher_user_id', $row->teacher_user_id)->value('max_daily_sessions');
            abort_if($teacherDailyLimit !== null && $teacherDailyCount >= (int) $teacherDailyLimit, 422, 'سقف جلسات روزانهٔ کاری این معلم تکمیل است.');
            abort_if(DB::table('timetable_entries')->where('timetable_run_id', $run)->where('id', '!=', $entry)->where('timetable_period_id', $period->id)->where(fn ($q) => $q->where('teacher_user_id', $row->teacher_user_id)->orWhere('classroom_id', $row->classroom_id))->exists(), 422, 'تداخل معلم یا کلاس در این زنگ وجود دارد.');
            $roomId = $v['room_id'] ?? null;
            $room = $roomId ? DB::table('timetable_rooms')->where('organization_id', $organization->id)->where('academic_year', $record->academic_year)->where('config_version', $record->config_version)->where('id', $roomId)->where('active', true)->first() : null;
            $homeRoomId = DB::table('classroom_timetable_rooms')->where('organization_id', $organization->id)->where('academic_year', $record->academic_year)->where('config_version', $record->config_version)->where('classroom_id', $row->classroom_id)->value('room_id');
            if ($homeRoomId) {
                abort_unless($roomId === $homeRoomId, 422, 'برای این کلاس باید اتاق ثابت ثبت‌شده انتخاب شود.');
            }
            if ($row->required_room_type) {
                abort_unless($room && $room->room_type === $row->required_room_type, 422, 'برای این درس اتاق ویژهٔ سازگار انتخاب کنید.');
            }
            if ($roomId) {
                abort_unless($room, 422, 'اتاق انتخاب‌شده معتبر نیست.');
                $classSize = DB::table('student_enrollments')->where('organization_id', $organization->id)->where('academic_year', $record->academic_year)->where('classroom_id', $row->classroom_id)->where('status', 'active')->distinct('student_id')->count('student_id');
                abort_if($room->capacity && (int) $room->capacity < $classSize, 422, 'ظرفیت اتاق برای تعداد دانش‌آموزان این کلاس کافی نیست.');
                abort_if(DB::table('timetable_entries')->where('timetable_run_id', $run)->where('id', '!=', $entry)->where('room_id', $roomId)->where('timetable_period_id', $period->id)->exists(), 422, 'این اتاق در زنگ انتخاب‌شده رزرو است.');
            }
            DB::table('timetable_entries')->where('organization_id', $organization->id)->where('timetable_run_id', $run)->where('id', $entry)->update(['timetable_period_id' => $period->id, 'room_id' => $roomId, 'updated_at' => now()]);
            $audit->record('timetable.entry_manually_moved', $organization->id, null, ['run_id' => $run, 'entry_id' => $entry, 'period_id' => $period->id, 'room_id' => $roomId]);

            return response()->json(['message' => 'تغییر ذخیره شد.', 'entries' => $this->entries($organization->id, $run)]);
        });
    }

    public function publish(Request $request, string $run, AuditLogger $audit)
    {
        [$organization] = $this->managerScope($request);

        return DB::transaction(function () use ($organization, $run, $audit) {
            DB::table('organizations')->where('id', $organization->id)->lockForUpdate()->first();
            $record = DB::table('timetable_runs')->where('organization_id', $organization->id)->where('id', $run)->lockForUpdate()->first();
            abort_unless($record, 404);
            abort_if($record->status !== 'draft', 409, 'فقط پیش‌نویس قابل انتشار است.');
            $latestVersion = (int) (DB::table('timetable_periods')->where('organization_id', $organization->id)->where('academic_year', $record->academic_year)->max('config_version') ?? 0);
            abort_if($latestVersion !== (int) $record->config_version, 409, 'این سناریو براساس ورودی قدیمی ساخته شده است؛ سناریویی از نسخهٔ جدید تولید کنید.');
            $entries = DB::table('timetable_entries')->where('organization_id', $organization->id)->where('timetable_run_id', $run)->get();
            $required = DB::table('teaching_assignments')->where('organization_id', $organization->id)->where('academic_year', $record->academic_year)->where('config_version', $record->config_version)->where('active', true)->sum('weekly_sessions');
            abort_if($entries->count() !== (int) $required, 422, 'تعداد جلسات پیش‌نویس با ساعات مصوب برابر نیست.');
            $invalidAssignment = DB::table('timetable_entries as e')->leftJoin('teaching_assignments as a', 'a.id', '=', 'e.teaching_assignment_id')
                ->where('e.timetable_run_id', $run)->where(fn ($q) => $q->where('e.organization_id', '!=', $organization->id)->orWhereNull('a.id')->orWhere('a.organization_id', '!=', $organization->id)->orWhere('a.academic_year', '!=', $record->academic_year)->orWhere('a.config_version', '!=', $record->config_version)->orWhere('a.active', false)->orWhereColumn('a.classroom_id', '!=', 'e.classroom_id')->orWhereColumn('a.teacher_user_id', '!=', 'e.teacher_user_id'))->exists();
            abort_if($invalidAssignment, 422, 'یکی از تخصیص‌های برنامه با کلاس، معلم یا نسخهٔ تنظیمات هم‌خوان نیست.');
            $invalidPeriod = DB::table('timetable_entries as e')->leftJoin('timetable_periods as p', 'p.id', '=', 'e.timetable_period_id')
                ->where('e.timetable_run_id', $run)->where(fn ($q) => $q->whereNull('p.id')->orWhere('p.organization_id', '!=', $organization->id)->orWhere('p.academic_year', '!=', $record->academic_year)->orWhere('p.config_version', '!=', $record->config_version)->orWhere('p.is_teaching', false))->exists();
            abort_if($invalidPeriod, 422, 'یکی از زنگ‌های برنامه متعلق به نسخهٔ جاری یا آموزشی نیست.');
            $mismatched = DB::table('teaching_assignments as a')->leftJoin('timetable_entries as e', function ($join) use ($run) {
                $join->on('e.teaching_assignment_id', '=', 'a.id')->where('e.timetable_run_id', '=', $run);
            })
                ->where('a.organization_id', $organization->id)->where('a.academic_year', $record->academic_year)->where('a.config_version', $record->config_version)->where('a.active', true)
                ->groupBy('a.id', 'a.weekly_sessions')->havingRaw('COUNT(e.id) <> a.weekly_sessions')->exists();
            abort_if($mismatched, 422, 'تعداد جلسات یکی از درس‌ها با برنامهٔ مصوب برابر نیست.');
            $invalidClass = DB::table('timetable_entries as e')->leftJoin('classrooms as c', 'c.id', '=', 'e.classroom_id')->where('e.timetable_run_id', $run)->where(fn ($q) => $q->whereNull('c.id')->orWhere('c.organization_id', '!=', $organization->id)->orWhere('c.academic_year', '!=', $record->academic_year)->orWhere('c.status', '!=', 'active'))->exists();
            abort_if($invalidClass, 422, 'یکی از کلاس‌های برنامه دیگر فعال یا متعلق به این سال تحصیلی نیست.');
            $dailyLimitExceeded = DB::table('timetable_entries as e')->join('timetable_periods as p', 'p.id', '=', 'e.timetable_period_id')->join('teaching_assignments as a', 'a.id', '=', 'e.teaching_assignment_id')
                ->where('e.timetable_run_id', $run)->groupBy('a.classroom_id', 'p.day_of_week', DB::raw('LOWER(TRIM(a.subject))'))
                ->havingRaw('COUNT(*) > MIN(a.max_per_day)')->exists();
            abort_if($dailyLimitExceeded, 422, 'سقف جلسات روزانهٔ یکی از درس‌ها نقض شده است.');
            $teacherWeeklyLimitExceeded = DB::table('timetable_entries as e')->join('teacher_timetable_limits as l', function ($join) use ($organization, $record) {
                $join->on('l.teacher_user_id', '=', 'e.teacher_user_id')->where('l.organization_id', '=', $organization->id)->where('l.academic_year', '=', $record->academic_year)->where('l.config_version', '=', $record->config_version);
            })
                ->where('e.timetable_run_id', $run)->whereNotNull('l.max_weekly_sessions')->groupBy('e.teacher_user_id', 'l.max_weekly_sessions')->havingRaw('COUNT(*) > l.max_weekly_sessions')->exists();
            abort_if($teacherWeeklyLimitExceeded, 422, 'سقف ساعات هفتگی کاری یک معلم نقض شده است.');
            $teacherDailyLimitExceeded = DB::table('timetable_entries as e')->join('timetable_periods as p', 'p.id', '=', 'e.timetable_period_id')->join('teacher_timetable_limits as l', function ($join) use ($organization, $record) {
                $join->on('l.teacher_user_id', '=', 'e.teacher_user_id')->where('l.organization_id', '=', $organization->id)->where('l.academic_year', '=', $record->academic_year)->where('l.config_version', '=', $record->config_version);
            })
                ->where('e.timetable_run_id', $run)->whereNotNull('l.max_daily_sessions')->groupBy('e.teacher_user_id', 'p.day_of_week', 'l.max_daily_sessions')->havingRaw('COUNT(*) > l.max_daily_sessions')->exists();
            abort_if($teacherDailyLimitExceeded, 422, 'سقف جلسات روزانهٔ کاری یک معلم نقض شده است.');
            $nonTeaching = DB::table('timetable_entries as e')->join('timetable_periods as p', 'p.id', '=', 'e.timetable_period_id')->where('e.timetable_run_id', $run)->where('p.is_teaching', false)->exists();
            abort_if($nonTeaching, 422, 'در برنامهٔ نهایی زنگ غیرآموزشی تخصیص داده شده است.');
            $duplicates = DB::table('timetable_entries')->where('timetable_run_id', $run)->select('teacher_user_id', 'timetable_period_id')->groupBy('teacher_user_id', 'timetable_period_id')->havingRaw('COUNT(*) > 1')->exists();
            abort_if($duplicates, 422, 'تداخل زمانی معلم شناسایی شد؛ انتشار مسدود شد.');
            $unavailable = DB::table('timetable_entries as e')->join('teacher_availabilities as a', function ($join) use ($organization, $record) {
                $join->on('a.teacher_user_id', '=', 'e.teacher_user_id')->on('a.timetable_period_id', '=', 'e.timetable_period_id')
                    ->where('a.organization_id', '=', $organization->id)->where('a.academic_year', '=', $record->academic_year)->where('a.config_version', '=', $record->config_version);
            })->where('e.timetable_run_id', $run)->exists();
            abort_if($unavailable, 422, 'در برنامهٔ نهایی زنگی در زمان عدم‌دسترسی معلم قرار گرفته است.');
            $invalidRoom = DB::table('timetable_entries as e')->leftJoin('timetable_rooms as r', 'r.id', '=', 'e.room_id')->where('e.timetable_run_id', $run)->whereNotNull('e.room_id')->where(fn ($q) => $q->whereNull('r.id')->orWhere('r.organization_id', '!=', $organization->id)->orWhere('r.academic_year', '!=', $record->academic_year)->orWhere('r.config_version', '!=', $record->config_version)->orWhere('r.active', false))->exists();
            abort_if($invalidRoom, 422, 'یکی از اتاق‌های برنامه متعلق به نسخهٔ جاری نیست یا غیرفعال است.');
            $homeRoomMismatch = DB::table('timetable_entries as e')->join('teaching_assignments as a', 'a.id', '=', 'e.teaching_assignment_id')->join('classroom_timetable_rooms as h', function ($join) use ($organization, $record) {
                $join->on('h.classroom_id', '=', 'e.classroom_id')->where('h.organization_id', '=', $organization->id)->where('h.academic_year', '=', $record->academic_year)->where('h.config_version', '=', $record->config_version);
            })
                ->where('e.timetable_run_id', $run)->where(fn ($q) => $q->whereNull('e.room_id')->orWhereColumn('e.room_id', '!=', 'h.room_id'))->exists();
            abort_if($homeRoomMismatch, 422, 'اتاق ثابت یکی از کلاس‌ها در برنامه رعایت نشده است.');
            $roomMismatch = DB::table('timetable_entries as e')->join('teaching_assignments as a', 'a.id', '=', 'e.teaching_assignment_id')->leftJoin('timetable_rooms as r', 'r.id', '=', 'e.room_id')
                ->where('e.timetable_run_id', $run)->whereNotNull('a.required_room_type')->where(fn ($q) => $q->whereNull('r.id')->orWhere('r.active', false)->orWhereColumn('r.room_type', '!=', 'a.required_room_type'))->exists();
            abort_if($roomMismatch, 422, 'اتاق ویژهٔ یکی از درس‌ها معتبر نیست.');
            $roomCapacityMismatch = DB::table('timetable_entries as e')->join('timetable_rooms as r', 'r.id', '=', 'e.room_id')->where('e.timetable_run_id', $run)->whereNotNull('r.capacity')
                ->whereRaw('r.capacity < (select count(distinct se.student_id) from student_enrollments se where se.organization_id = e.organization_id and se.academic_year = ? and se.classroom_id = e.classroom_id and se.status = ?)', [$record->academic_year, 'active'])->exists();
            abort_if($roomCapacityMismatch, 422, 'ظرفیت یکی از اتاق‌ها برای تعداد دانش‌آموزان کلاس کافی نیست.');
            $invalidTeacher = DB::table('timetable_entries as e')->leftJoin('organization_memberships as m', function ($join) use ($organization) {
                $join->on('m.user_id', '=', 'e.teacher_user_id')->where('m.organization_id', '=', $organization->id)->where('m.role_key', '=', 'teacher')->where('m.status', '=', 'active')->where(fn ($q) => $q->whereNull('m.starts_at')->orWhere('m.starts_at', '<=', now()))->where(fn ($q) => $q->whereNull('m.ends_at')->orWhere('m.ends_at', '>=', now()));
            })->leftJoin('users as tu', 'tu.id', '=', 'e.teacher_user_id')
                ->where('e.timetable_run_id', $run)->where(fn ($q) => $q->whereNull('m.id')->orWhereNull('tu.id')->orWhere('tu.status', '!=', 'active'))->exists();
            abort_if($invalidTeacher, 422, 'یکی از معلمان برنامه دیگر عضو فعال مدرسه نیست.');
            DB::table('timetable_runs')->where('organization_id', $organization->id)->where('academic_year', $record->academic_year)->where('status', 'published')->update(['status' => 'archived', 'updated_at' => now()]);
            DB::table('timetable_runs')->where('organization_id', $organization->id)->where('id', $run)->update(['status' => 'published', 'published_at' => now(), 'updated_at' => now()]);
            $audit->record('timetable.published', $organization->id, null, ['run_id' => $run, 'academic_year' => $record->academic_year, 'config_version' => $record->config_version, 'scenario_number' => $record->scenario_number, 'entry_count' => $entries->count()]);

            return response()->json(['message' => 'برنامه منتشر شد.', 'run_id' => $run]);
        }, 3);
    }

    private function entries(string $organizationId, string $runId)
    {
        $run = DB::table('timetable_runs')->where('organization_id', $organizationId)->where('id', $runId)->first();
        if (! $run) {
            return collect();
        }
        $classSize = DB::table('student_enrollments')->selectRaw('COUNT(DISTINCT student_id)')->whereColumn('organization_id', 'e.organization_id')->whereColumn('classroom_id', 'e.classroom_id')->where('academic_year', $run->academic_year)->where('status', 'active');
        $homeRoom = DB::table('classroom_timetable_rooms')->select('room_id')->whereColumn('organization_id', 'e.organization_id')->whereColumn('classroom_id', 'e.classroom_id')->where('academic_year', $run->academic_year)->where('config_version', $run->config_version)->limit(1);

        return DB::table('timetable_entries as e')->join('timetable_periods as p', 'p.id', '=', 'e.timetable_period_id')
            ->join('users as u', 'u.id', '=', 'e.teacher_user_id')->join('classrooms as c', 'c.id', '=', 'e.classroom_id')
            ->join('teaching_assignments as a', 'a.id', '=', 'e.teaching_assignment_id')->leftJoin('timetable_rooms as r', 'r.id', '=', 'e.room_id')
            ->where('e.organization_id', $organizationId)->where('e.timetable_run_id', $runId)
            ->select('e.*', 'p.day_of_week', 'p.period_number', 'p.starts_at', 'p.ends_at', 'a.subject', 'a.required_room_type', 'u.name as teacher_name', 'c.grade', 'c.field_of_study', 'c.section_name', 'r.name as room_name')
            ->selectSub($classSize, 'class_size')->selectSub($homeRoom, 'home_room_id')->orderBy('p.day_of_week')->orderBy('p.period_number')->get();
    }
}
