<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Classroom;
use App\Models\GradeAssessment;
use App\Models\GradeEntry;
use App\Models\GradeReportPeriod;
use App\Models\GradeReportSnapshot;
use App\Models\GradeReportSnapshotReview;
use App\Models\GradingPolicyProfile;
use App\Models\Organization;
use App\Models\StudentEnrollment;
use App\Services\AuditLogger;
use App\Services\ClassroomRosterScope;
use App\Services\PersianSpreadsheetExportService;
use App\Services\StudentAccessScope;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

class GradebookController extends Controller
{
    public function __construct(private readonly ClassroomRosterScope $rosterScope) {}

    public function policies(Request $request)
    {
        $this->authorizePolicyView($request);
        $organization = $request->attributes->get('organization');
        $filters = $request->validate(['academic_year' => 'sometimes|nullable|string|max:20', 'status' => 'sometimes|in:active,pending,retired,all']);
        $items = GradingPolicyProfile::where('organization_id', $organization->id)
            ->when(! empty($filters['academic_year']), fn ($query) => $query->where('academic_year', $filters['academic_year']))
            ->when(($filters['status'] ?? 'active') !== 'all', fn ($query) => $query->where('status', $filters['status'] ?? 'active'))
            ->orderBy('academic_year')->orderBy('policy_code')->orderByDesc('version')->paginate(50);

        return response()->json($items)->header('Cache-Control', 'no-store, private');
    }

    public function createPolicy(Request $request, AuditLogger $audit)
    {
        $this->authorizePolicyManagement($request);
        if ($request->has('payload')) {
            $payload = json_decode((string) $request->input('payload'), true);
            abort_unless(is_array($payload), 422, 'ساختار اطلاعات پروفایل معتبر نیست.');
            $request->merge($payload);
        }
        $data = $request->validate([
            'academic_year' => 'required|string|max:20', 'policy_code' => 'required|string|max:60|regex:/^[A-Za-z0-9_-]+$/',
            'name' => 'required|string|max:120', 'school_level' => 'required|string|max:40', 'grade' => 'required|string|max:40',
            'academic_track' => 'required|string|max:80', 'subject_type' => 'required|string|max:60',
            'components' => 'required|array|min:1|max:20', 'components.*.code' => 'required|string|max:60|regex:/^[A-Za-z0-9_-]+$/|distinct',
            'components.*.label' => 'required|string|max:100', 'components.*.weight' => 'required|numeric|min:0.001|max:10000',
            'score_scale' => 'required|numeric|min:0.01|max:10000', 'precision_digits' => 'required|integer|min:0|max:4',
            'rounding_increment' => 'required|numeric|min:0.001|max:999.999', 'rounding_mode' => 'required|in:half_up,half_down,up,down',
            'passing_threshold' => 'sometimes|nullable|numeric|min:0|max:10000', 'regulation_reference' => 'sometimes|nullable|string|max:160',
            'regulation_version' => 'sometimes|nullable|string|max:100', 'regulation_source' => 'sometimes|nullable|string|max:4000',
            'profile_origin' => 'sometimes|in:school_override,official_candidate',
            'valid_from' => 'sometimes|nullable|date_format:Y-m-d', 'valid_until' => 'sometimes|nullable|date_format:Y-m-d|after_or_equal:valid_from',
            'subject_catalog' => 'sometimes|nullable|array|max:500',
            'subject_catalog.*.code' => 'required|string|max:60|distinct', 'subject_catalog.*.label' => 'required|string|max:120',
            'source_document' => 'sometimes|file|mimes:pdf|max:20480',
            'verification_note' => 'sometimes|nullable|string|max:2000',
        ]);
        $origin = $data['profile_origin'] ?? 'school_override';
        $sourceFile = $data['source_document'] ?? null;
        unset($data['source_document']);
        if ($origin === 'official_candidate') {
            $missing = [];
            foreach (['regulation_reference', 'regulation_version', 'regulation_source', 'valid_from', 'subject_catalog'] as $key) {
                if (empty($data[$key])) {
                    $missing[] = $key;
                }
            }
            abort_if($missing !== [] || ! $sourceFile, 422, 'پروفایل نامزد رسمی به مرجع، نسخه، منبع، PDF رسمی، تاریخ شروع اعتبار و نگاشت درس‌های مستند نیاز دارد.');
            abort_if(count($data['subject_catalog']) < 1, 422, 'فهرست کد/عنوان رسمی درس نمی‌تواند خالی باشد.');
        }
        $organization = $request->attributes->get('organization');
        $profileId = (string) Str::ulid();
        $storedPath = null;
        $sourceHash = null;
        $sourceName = null;
        $sourceMime = null;
        $sourceSize = null;
        if ($sourceFile) {
            $directory = 'gradebook-policy-documents/'.$organization->id;
            $sourceName = mb_substr(basename($sourceFile->getClientOriginalName()), 0, 180);
            $sourceMime = $sourceFile->getMimeType();
            $sourceSize = (int) $sourceFile->getSize();
            $sourceHash = hash_file('sha256', $sourceFile->getRealPath());
            abort_unless(is_string($sourceHash), 422, 'محاسبهٔ hash فایل رسمی ممکن نشد.');
            $storedPath = $directory.'/'.$profileId.'.pdf';
            try {
                abort_unless(Storage::disk('private')->putFileAs($directory, $sourceFile, $profileId.'.pdf'), 500, 'ذخیرهٔ امن سند رسمی انجام نشد.');
            } catch (\Throwable $exception) {
                Storage::disk('private')->delete($storedPath);
                throw $exception;
            }
        }
        try {
            $profile = DB::transaction(function () use ($organization, $request, $data, $audit, $origin, $profileId, $storedPath, $sourceHash, $sourceName, $sourceMime, $sourceSize) {
                Organization::whereKey($organization->id)->lockForUpdate()->firstOrFail();
                $latest = GradingPolicyProfile::where('organization_id', $organization->id)->where('academic_year', $data['academic_year'])->where('policy_code', $data['policy_code'])->lockForUpdate()->orderByDesc('version')->first();
                if ($origin === 'school_override') {
                    GradingPolicyProfile::where('organization_id', $organization->id)->where('academic_year', $data['academic_year'])
                        ->where('policy_code', $data['policy_code'])->where('profile_origin', 'school_override')->where('status', 'active')
                        ->update(['status' => 'retired', 'updated_at' => now()]);
                }
                $profile = GradingPolicyProfile::create($data + [
                    'id' => $profileId, 'organization_id' => $organization->id,
                    'version' => ($latest?->version ?? 0) + 1,
                    'status' => $origin === 'official_candidate' ? 'pending' : 'active',
                    'profile_origin' => $origin,
                    'verification_status' => $origin === 'official_candidate' ? 'pending' : 'local_override',
                    'source_document_path' => $storedPath,
                    'source_document_name' => $sourceName,
                    'source_document_mime' => $sourceMime,
                    'source_document_size' => $sourceSize,
                    'source_document_sha256' => $sourceHash,
                    'created_by' => $request->user()->id,
                ]);
                $audit->record('gradebook.policy_profile.created', $organization->id, $profile, ['policy_code' => $profile->policy_code, 'version' => $profile->version, 'academic_year' => $profile->academic_year, 'component_count' => count($profile->components), 'profile_origin' => $profile->profile_origin, 'verification_status' => $profile->verification_status, 'valid_from' => $profile->valid_from?->format('Y-m-d'), 'valid_until' => $profile->valid_until?->format('Y-m-d'), 'source_document_sha256' => $profile->source_document_sha256]);

                return $profile->fresh();
            }, 3);
        } catch (\Throwable $exception) {
            if ($storedPath) {
                Storage::disk('private')->delete($storedPath);
            }
            throw $exception;
        }

        return response()->json(['profile' => $profile], 201)->header('Cache-Control', 'no-store, private');
    }

    public function verifyPolicy(Request $request, string $profileId, AuditLogger $audit)
    {
        abort_unless($this->isManager($request), 403, 'تأیید پروفایل رسمی فقط برای مدیر مدرسه/سازمان مجاز است.');
        $data = $request->validate([
            'decision' => 'required|in:approved,rejected',
            'note' => 'required|string|min:5|max:2000',
        ]);
        $organization = $request->attributes->get('organization');
        $profile = DB::transaction(function () use ($organization, $request, $profileId, $data, $audit) {
            Organization::whereKey($organization->id)->lockForUpdate()->firstOrFail();
            $profile = GradingPolicyProfile::where('organization_id', $organization->id)->whereKey($profileId)->lockForUpdate()->firstOrFail();
            abort_unless($profile->profile_origin === 'official_candidate' && $profile->verification_status === 'pending' && $profile->status === 'pending', 409, 'فقط پروفایل رسمیِ در انتظار بررسی قابل تعیین تکلیف است.');
            abort_unless((string) $profile->created_by !== (string) $request->user()->id, 403, 'تأییدکننده باید با ایجادکنندهٔ پروفایل متفاوت باشد.');
            if ($data['decision'] === 'approved') {
                abort_if(! $profile->regulation_reference || ! $profile->regulation_version || ! $profile->regulation_source
                    || ! preg_match('/^[a-fA-F0-9]{64}$/', (string) $profile->source_document_sha256)
                    || ! $profile->valid_from || empty($profile->subject_catalog)
                    || ! $profile->source_document_path || ! Storage::disk('private')->exists($profile->source_document_path)
                    || ! hash_equals((string) $profile->source_document_sha256, hash('sha256', Storage::disk('private')->get($profile->source_document_path))),
                    422, 'فایل PDF رسمی، hash، بازهٔ اعتبار و فهرست کدهای درس باید کامل و سالم باشند.');
                GradingPolicyProfile::where('organization_id', $organization->id)->where('academic_year', $profile->academic_year)
                    ->where('policy_code', $profile->policy_code)->where('status', 'active')->where('id', '!=', $profile->id)
                    ->update(['status' => 'retired', 'updated_at' => now()]);
                $profile->update([
                    'status' => 'active', 'verification_status' => 'approved',
                    'verification_note' => trim($data['note']), 'rejection_reason' => null,
                    'verified_by' => $request->user()->id, 'verified_at' => now(),
                ]);
            } else {
                $profile->update([
                    'status' => 'retired', 'verification_status' => 'rejected',
                    'rejection_reason' => trim($data['note']), 'verification_note' => null,
                    'verified_by' => $request->user()->id, 'verified_at' => now(),
                ]);
            }
            $audit->record('gradebook.policy_profile.'.$data['decision'], $organization->id, $profile, [
                'policy_code' => $profile->policy_code, 'version' => $profile->version,
                'decision' => $data['decision'], 'creator_id' => $profile->created_by,
                'verified_by' => $profile->verified_by, 'source_document_sha256' => $profile->source_document_sha256,
                'valid_from' => $profile->valid_from?->format('Y-m-d'), 'valid_until' => $profile->valid_until?->format('Y-m-d'),
                'subject_count' => count($profile->subject_catalog ?? []),
            ]);

            return $profile->fresh();
        }, 3);

        return response()->json(['profile' => $profile])->header('Cache-Control', 'no-store, private');
    }

    public function downloadPolicyDocument(Request $request, string $profileId, AuditLogger $audit)
    {
        abort_unless($this->isManager($request), 403, 'دریافت سند رسمی فقط برای مدیر مدرسه/سازمان مجاز است.');
        $organization = $request->attributes->get('organization');
        $profile = GradingPolicyProfile::where('organization_id', $organization->id)->whereKey($profileId)->firstOrFail();
        abort_unless($profile->profile_origin === 'official_candidate' && $profile->source_document_path
            && Storage::disk('private')->exists($profile->source_document_path), 404, 'سند رسمی پیدا نشد.');
        $contents = Storage::disk('private')->get($profile->source_document_path);
        abort_unless(hash_equals((string) $profile->source_document_sha256, hash('sha256', $contents)), 409, 'یکپارچگی سند PDF رسمی تأیید نشد.');
        $audit->record('gradebook.policy_document.downloaded', $organization->id, $profile, ['source_document_sha256' => $profile->source_document_sha256]);
        $filename = preg_replace('/[^A-Za-z0-9._-]/', '_', basename((string) $profile->source_document_name)) ?: 'official-source.pdf';

        return response($contents, 200, [
            'Content-Type' => 'application/pdf', 'Content-Length' => (string) strlen($contents),
            'Content-Disposition' => 'attachment; filename="'.$filename.'"',
            'Cache-Control' => 'no-store, private', 'X-Content-Type-Options' => 'nosniff',
            'Referrer-Policy' => 'no-referrer',
        ]);
    }

    public function classrooms(Request $request)
    {
        $organization = $request->attributes->get('organization');
        $membership = $request->attributes->get('membership');
        $query = Classroom::where('organization_id', $organization->id)->where('status', 'active');
        if (! $this->isManager($request) && ! ($membership?->hasPermission('grades.manage') ?? false)) {
            abort_unless($membership?->role_key === 'teacher', 403, 'فهرست کلاس‌های دفتر نمره در دسترس نیست.');
            $query->whereIn('id', $this->assignedClassroomIds($request, $organization->id));
        }
        $items = $query->orderByDesc('academic_year')->orderBy('grade')->orderBy('section_name')
            ->get(['id', 'academic_year', 'grade', 'field_of_study', 'section_name']);

        return response()->json(['data' => $items])->header('Cache-Control', 'no-store, private');
    }

    public function assessments(Request $request)
    {
        $filters = $request->validate(['classroom_id' => 'sometimes|nullable|ulid', 'report_period_id' => 'sometimes|nullable|ulid', 'page' => 'sometimes|integer|min:1']);
        $organization = $request->attributes->get('organization');
        $query = GradeAssessment::where('organization_id', $organization->id);
        if (! empty($filters['classroom_id'])) {
            $classroom = Classroom::where('organization_id', $organization->id)->whereKey($filters['classroom_id'])->firstOrFail();
            $this->authorizeClassroom($request, $classroom);
            $query->where('classroom_id', $classroom->id);
        } elseif (! $this->isManager($request) && ! ($request->attributes->get('membership')?->hasPermission('grades.manage') ?? false)) {
            $query->whereIn('classroom_id', $this->assignedClassroomIds($request, $organization->id));
        }
        if (! empty($filters['report_period_id'])) {
            $query->where('report_period_id', $filters['report_period_id']);
        }
        $page = $query->with(['classroom:id,academic_year,grade,field_of_study,section_name', 'reportPeriod:id,name,academic_year,starts_on,ends_on', 'policyProfile:id,policy_code,version,name,components,score_scale,precision_digits,rounding_increment,rounding_mode,passing_threshold,profile_origin,verification_status,valid_from,valid_until,regulation_reference,regulation_version,source_document_sha256,verified_at,profile_origin,verification_status,valid_from,valid_until,regulation_reference,regulation_version,source_document_sha256,verified_at'])
            ->withCount('entries')->orderByDesc('created_at')->paginate(50);

        return response()->json($page)->header('Cache-Control', 'no-store, private');
    }

    public function createAssessment(Request $request, AuditLogger $audit)
    {
        $data = $request->validate([
            'classroom_id' => 'required|ulid', 'report_period_id' => 'required|ulid', 'policy_profile_id' => 'required|ulid',
            'subject_code' => 'required|string|max:60', 'subject_name' => 'required|string|max:120',
            'component_code' => 'required|string|max:60', 'title' => 'required|string|max:160',
            'maximum_score' => 'required|numeric|gt:0|max:99999.99',
        ]);
        $organization = $request->attributes->get('organization');
        $classroom = Classroom::where('organization_id', $organization->id)->whereKey($data['classroom_id'])->firstOrFail();
        $this->authorizeClassroom($request, $classroom);
        $period = GradeReportPeriod::where('organization_id', $organization->id)->whereKey($data['report_period_id'])->where('status', 'active')->firstOrFail();
        $profile = GradingPolicyProfile::where('organization_id', $organization->id)->whereKey($data['policy_profile_id'])->where('status', 'active')->firstOrFail();
        abort_unless($profile->profile_origin !== 'official_candidate' || $profile->verification_status === 'approved', 422, 'پروفایل رسمی تا تأیید مستقل قابل استفاده نیست.');
        abort_if($profile->valid_from && $period->starts_on->lt($profile->valid_from), 422, 'تاریخ شروع دوره پیش از اعتبار پروفایل است.');
        abort_if($profile->valid_until && $period->ends_on->gt($profile->valid_until), 422, 'تاریخ پایان دوره پس از اعتبار پروفایل است.');
        if ($profile->profile_origin === 'official_candidate') {
            $officialSubject = collect($profile->subject_catalog ?? [])->firstWhere('code', $data['subject_code']);
            abort_unless($officialSubject && trim($officialSubject['label']) === trim($data['subject_name']), 422, 'کد و عنوان درس باید دقیقاً با فهرست رسمی تأییدشدهٔ پروفایل تطبیق کند.');
        }
        abort_unless($period->academic_year === $classroom->academic_year && $profile->academic_year === $classroom->academic_year, 422, 'سال تحصیلی بازه، پروفایل نمره‌دهی و کلاس باید یکسان باشد.');
        abort_unless($profile->grade === $classroom->grade && ($profile->academic_track === 'general' || $profile->academic_track === ($classroom->field_of_study ?: 'general')), 422, 'پروفایل برای پایه/رشتهٔ این کلاس تعریف نشده است.');
        abort_unless(collect($profile->components)->contains(fn ($component) => ($component['code'] ?? null) === $data['component_code']), 422, 'مؤلفهٔ انتخاب‌شده در نسخهٔ پروفایل وجود ندارد.');
        $assessment = DB::transaction(function () use ($data, $organization, $classroom, $period, $profile, $request, $audit) {
            Classroom::where('organization_id', $organization->id)->whereKey($classroom->id)->lockForUpdate()->firstOrFail();
            $existingSubject = GradeAssessment::where('organization_id', $organization->id)
                ->where('classroom_id', $classroom->id)->where('subject_code', $data['subject_code'])
                ->where('report_period_id', $period->id)->lockForUpdate()->get();
            abort_unless($existingSubject->every(fn (GradeAssessment $item) => $item->subject_name === $data['subject_name']), 422, 'کد درس در این بازه قبلاً با نام دیگری ثبت شده است.');
            abort_unless($existingSubject->every(fn (GradeAssessment $item) => $item->policy_profile_id === $profile->id), 422, 'همهٔ مؤلفه‌های یک درس در یک بازه باید از یک نسخهٔ پروفایل نمره‌دهی استفاده کنند.');
            $assessment = GradeAssessment::create($data + [
                'id' => (string) Str::ulid(), 'organization_id' => $organization->id,
                'status' => 'draft', 'created_by' => $request->user()->id,
            ]);
            $audit->record('gradebook.assessment.created', $organization->id, $assessment, ['classroom_id' => $classroom->id, 'report_period_id' => $period->id, 'policy_profile_id' => $profile->id, 'component_code' => $assessment->component_code]);

            return $assessment;
        }, 3);

        return response()->json(['assessment' => $assessment->load(['classroom', 'reportPeriod', 'policyProfile'])], 201)->header('Cache-Control', 'no-store, private');
    }

    public function entries(Request $request, string $assessmentId)
    {
        $organization = $request->attributes->get('organization');
        $assessment = GradeAssessment::where('organization_id', $organization->id)->whereKey($assessmentId)->with('classroom')->firstOrFail();
        $this->authorizeClassroom($request, $assessment->classroom);
        $period = GradeReportPeriod::where('organization_id', $organization->id)->whereKey($assessment->report_period_id)->firstOrFail();
        $students = $this->rosterScope->periodEnrollments($organization->id, $assessment->classroom, $period)
            ->get()->pluck('student')->filter()->unique('id')->values();
        $entries = GradeEntry::where('organization_id', $organization->id)->where('assessment_id', $assessment->id)->get()->keyBy('student_id');

        return response()->json([
            'assessment' => $assessment->load(['reportPeriod:id,name,starts_on,ends_on', 'policyProfile:id,policy_code,version,components,score_scale,precision_digits,rounding_increment,rounding_mode,passing_threshold']),
            'students' => $students->map(fn ($student) => ['id' => $student->id, 'name' => trim($student->first_name.' '.$student->last_name), 'student_number' => $student->student_number, 'entry' => $entries->get($student->id) ? $this->presentEntry($entries->get($student->id)) : null]),
        ])->header('Cache-Control', 'no-store, private');
    }

    public function saveEntries(Request $request, string $assessmentId, AuditLogger $audit)
    {
        $data = $request->validate([
            'expected_revision' => 'required|integer|min:1', 'entries' => 'required|array|min:1|max:1000',
            'entries.*.student_id' => 'required|ulid|distinct', 'entries.*.mark_status' => 'required|in:scored,absent,excused,not_assessed',
            'entries.*.score' => 'nullable|numeric|min:0', 'entries.*.teacher_note' => 'sometimes|nullable|string|max:1000',
        ]);
        $organization = $request->attributes->get('organization');
        $result = DB::transaction(function () use ($organization, $request, $assessmentId, $data, $audit) {
            $assessment = GradeAssessment::where('organization_id', $organization->id)->whereKey($assessmentId)->lockForUpdate()->firstOrFail();
            $classroom = Classroom::where('organization_id', $organization->id)->whereKey($assessment->classroom_id)->firstOrFail();
            $this->authorizeClassroom($request, $classroom);
            abort_unless($assessment->status === 'draft', 409, 'فقط دفتر نمرهٔ پیش‌نویس قابل ویرایش است.');
            abort_unless($assessment->revision === $data['expected_revision'], 409, 'دفتر نمره هم‌زمان تغییر کرده؛ صفحه را تازه‌سازی و دوباره بررسی کنید.');
            $period = GradeReportPeriod::where('organization_id', $organization->id)->whereKey($assessment->report_period_id)
                ->where('academic_year', $classroom->academic_year)->firstOrFail();
            $roster = $this->rosterScope->periodEnrollments($organization->id, $classroom, $period)
                ->pluck('student_id')->unique()->sort()->values();
            $submitted = collect($data['entries'])->pluck('student_id')->sort()->values();
            abort_unless($submitted->all() === $roster->all(), 422, 'ذخیره باید دقیقاً همهٔ دانش‌آموزان دارای enrollment در بازهٔ این گزارش را شامل شود.');
            foreach ($data['entries'] as $entry) {
                $scored = $entry['mark_status'] === 'scored';
                abort_unless($scored ? array_key_exists('score', $entry) && $entry['score'] !== null : ! array_key_exists('score', $entry) || $entry['score'] === null, 422, 'برای نمرهٔ عددی نمره لازم است و برای غیبت/ارزیابی‌نشده نباید صفر فرضی ذخیره شود.');
                if ($scored) {
                    abort_if((float) $entry['score'] > (float) $assessment->maximum_score, 422, 'نمره از سقف نمرهٔ این ارزیابی بیشتر است.');
                }
            }
            $changes = [];
            foreach ($data['entries'] as $entry) {
                $existing = GradeEntry::where('organization_id', $organization->id)->where('assessment_id', $assessment->id)->where('student_id', $entry['student_id'])->first();
                $before = $existing ? ['score' => $existing->score === null ? null : (float) $existing->score, 'mark_status' => $existing->mark_status] : null;
                $saved = GradeEntry::updateOrCreate(
                    ['assessment_id' => $assessment->id, 'student_id' => $entry['student_id']],
                    ['id' => $existing?->id ?: (string) Str::ulid(), 'organization_id' => $organization->id,
                        'mark_status' => $entry['mark_status'], 'score' => $entry['mark_status'] === 'scored' ? $entry['score'] : null,
                        'teacher_note' => isset($entry['teacher_note']) ? trim($entry['teacher_note']) : null, 'entered_by' => $request->user()->id]
                );
                $changes[] = ['grade_entry_id' => $saved->id, 'before' => $before, 'after' => ['score' => $saved->score === null ? null : (float) $saved->score, 'mark_status' => $saved->mark_status]];
            }
            $assessment->revision = $assessment->revision + 1;
            $assessment->save();
            $audit->record('gradebook.entries.saved', $organization->id, $assessment, ['entry_count' => count($data['entries']), 'revision' => $assessment->revision, 'changes' => $changes]);

            return $assessment->fresh();
        }, 3);

        return response()->json(['assessment' => $result])->header('Cache-Control', 'no-store, private');
    }

    public function submit(Request $request, string $assessmentId, AuditLogger $audit)
    {
        $organization = $request->attributes->get('organization');
        $assessment = DB::transaction(function () use ($organization, $request, $assessmentId, $audit) {
            $assessment = GradeAssessment::where('organization_id', $organization->id)->whereKey($assessmentId)->lockForUpdate()->firstOrFail();
            $classroom = Classroom::where('organization_id', $organization->id)->whereKey($assessment->classroom_id)->firstOrFail();
            $this->authorizeClassroom($request, $classroom);
            abort_unless($assessment->status === 'draft', 409, 'فقط دفتر پیش‌نویس را می‌توان ارسال کرد.');
            $period = GradeReportPeriod::where('organization_id', $organization->id)->whereKey($assessment->report_period_id)
                ->where('academic_year', $classroom->academic_year)->firstOrFail();
            $rosterIds = $this->rosterScope->periodEnrollments($organization->id, $classroom, $period)
                ->pluck('student_id')->unique()->sort()->values();
            $entryIds = GradeEntry::where('organization_id', $organization->id)->where('assessment_id', $assessment->id)->pluck('student_id')->unique()->sort()->values();
            abort_unless($rosterIds->isNotEmpty() && $rosterIds->all() === $entryIds->all(), 422, 'برای همهٔ دانش‌آموزان دارای enrollment در بازهٔ گزارش باید وضعیت نمره وجود داشته باشد؛ بررسی مجدد roster انجام دهید.');
            $assessment->update(['status' => 'submitted', 'submitted_by' => $request->user()->id, 'submitted_at' => now()]);
            $audit->record('gradebook.assessment.submitted', $organization->id, $assessment, ['revision' => $assessment->revision]);

            return $assessment->fresh();
        }, 3);

        return response()->json(['assessment' => $assessment])->header('Cache-Control', 'no-store, private');
    }

    public function publish(Request $request, string $assessmentId, AuditLogger $audit)
    {
        $this->authorizePolicyManagement($request);
        $organization = $request->attributes->get('organization');
        $assessment = DB::transaction(function () use ($organization, $request, $assessmentId, $audit) {
            $assessment = GradeAssessment::where('organization_id', $organization->id)->whereKey($assessmentId)->lockForUpdate()->firstOrFail();
            abort_unless($assessment->status === 'submitted', 409, 'فقط دفتر ارسال‌شده را می‌توان منتشر کرد.');
            $assessment->update(['status' => 'published', 'published_by' => $request->user()->id, 'published_at' => now()]);
            $audit->record('gradebook.assessment.published', $organization->id, $assessment, ['revision' => $assessment->revision]);

            return $assessment->fresh();
        }, 3);

        return response()->json(['assessment' => $assessment])->header('Cache-Control', 'no-store, private');
    }

    public function reopen(Request $request, string $assessmentId, AuditLogger $audit)
    {
        $this->authorizePolicyManagement($request);
        $data = $request->validate(['reason' => 'required|string|min:5|max:500']);
        $organization = $request->attributes->get('organization');
        $assessment = DB::transaction(function () use ($organization, $assessmentId, $data, $audit) {
            $assessment = GradeAssessment::where('organization_id', $organization->id)->whereKey($assessmentId)->lockForUpdate()->firstOrFail();
            abort_unless(in_array($assessment->status, ['submitted', 'published'], true), 409, 'فقط دفتر ارسال یا منتشرشده را می‌توان بازگشایی کرد.');
            $assessment->update(['status' => 'draft', 'submitted_by' => null, 'submitted_at' => null, 'published_by' => null, 'published_at' => null, 'revision' => $assessment->revision + 1]);
            $audit->record('gradebook.assessment.reopened', $organization->id, $assessment, ['reason' => $data['reason'], 'revision' => $assessment->revision]);

            return $assessment->fresh();
        }, 3);

        return response()->json(['assessment' => $assessment])->header('Cache-Control', 'no-store, private');
    }

    public function report(Request $request)
    {
        [$data, $organization, $classroom, $period] = $this->resolveReportContext($request);

        return response()->json(['report' => $this->buildReport($organization, $classroom, $period, $data['subject_code'])])
            ->header('Cache-Control', 'no-store, private');
    }

    public function publishReport(Request $request, AuditLogger $audit)
    {
        $this->authorizePolicyManagement($request);
        [$data, $organization, $classroom, $period] = $this->resolveReportContext($request);
        $snapshot = DB::transaction(function () use ($data, $organization, $classroom, $period, $request, $audit) {
            Organization::whereKey($organization->id)->lockForUpdate()->firstOrFail();
            $report = $this->buildReport($organization, $classroom, $period, $data['subject_code'], true);
            abort_unless(($report['status'] ?? null) === 'calculated' && count($report['rows'] ?? []) > 0, 422, 'برای انتشار، گزارش باید ارزیابی منتشرشده و roster فعال داشته باشد.');
            abort_unless(collect($report['rows'])->every(fn ($row) => $row['calculated_score'] !== null), 422, 'گزارش ناقص است؛ مؤلفه‌های دانش‌آموزان باید پیش از انتشار تکمیل شوند.');

            $assessments = GradeAssessment::where('organization_id', $organization->id)->where('classroom_id', $classroom->id)
                ->where('report_period_id', $period->id)->where('subject_code', $data['subject_code'])->where('status', 'published')
                ->orderBy('id')->lockForUpdate()->get(['id', 'revision']);
            $sourceRevisions = $assessments->mapWithKeys(fn (GradeAssessment $assessment) => [$assessment->id => $assessment->revision])->all();
            ksort($sourceRevisions);
            $latest = GradeReportSnapshot::where('organization_id', $organization->id)->where('classroom_id', $classroom->id)
                ->where('report_period_id', $period->id)->where('subject_code', $data['subject_code'])
                ->lockForUpdate()->orderByDesc('version')->first();
            abort_if($latest && $latest->source_assessment_revisions === $sourceRevisions, 409, 'این نسخه از ارزیابی‌ها قبلاً در کارنامه منتشر شده است.');

            $report['status'] = 'pending_review';
            $snapshot = GradeReportSnapshot::create([
                'id' => (string) Str::ulid(), 'organization_id' => $organization->id,
                'classroom_id' => $classroom->id, 'report_period_id' => $period->id,
                'subject_code' => $data['subject_code'], 'version' => ($latest?->version ?? 0) + 1,
                'source_assessment_revisions' => $sourceRevisions, 'report_payload' => $report,
                'status' => 'published', 'published_by' => $request->user()->id, 'published_at' => now(),
            ]);
            $audit->record('gradebook.report.published', $organization->id, $snapshot, [
                'version' => $snapshot->version, 'subject_code' => $snapshot->subject_code,
                'classroom_id' => $classroom->id, 'report_period_id' => $period->id,
                'assessment_count' => count($sourceRevisions), 'student_count' => count($report['rows']),
                'source_assessment_revisions' => $sourceRevisions,
            ]);

            return $snapshot;
        }, 3);

        return response()->json(['snapshot' => $snapshot], 201)->header('Cache-Control', 'no-store, private');
    }

    public function reviewReport(Request $request, string $snapshotId, AuditLogger $audit)
    {
        $this->authorizePolicyManagement($request);
        $data = $request->validate([
            'decision' => 'required|in:approved,rejected',
            'reason' => 'sometimes|nullable|string|min:5|max:500',
        ]);
        if ($data['decision'] === 'rejected') {
            $request->validate(['reason' => 'required|string|min:5|max:500']);
        }

        $organization = $request->attributes->get('organization');
        $review = DB::transaction(function () use ($organization, $request, $snapshotId, $data, $audit) {
            $snapshot = GradeReportSnapshot::where('organization_id', $organization->id)
                ->whereKey($snapshotId)->lockForUpdate()->firstOrFail();
            abort_unless($snapshot->status === 'published', 409, 'فقط snapshot ثابت‌شدهٔ کارنامه قابل بررسی است.');
            abort_if((string) $snapshot->published_by === (string) $request->user()->id, 403, 'بازبین باید فردی غیر از ناشر کارنامه باشد.');
            abort_if(GradeReportSnapshotReview::where('organization_id', $organization->id)->where('snapshot_id', $snapshot->id)->exists(), 409, 'این نسخه قبلاً بررسی نهایی شده است.');

            $review = GradeReportSnapshotReview::create([
                'id' => (string) Str::ulid(), 'organization_id' => $organization->id,
                'snapshot_id' => $snapshot->id, 'reviewer_id' => $request->user()->id,
                'decision' => $data['decision'], 'reason' => isset($data['reason']) ? trim($data['reason']) : null,
                'reviewed_at' => now(),
            ]);
            $audit->record('gradebook.report.reviewed', $organization->id, $review, [
                'snapshot_id' => $snapshot->id, 'version' => $snapshot->version,
                'decision' => $review->decision, 'reason' => $review->reason,
            ]);

            return $review->load('reviewer:id,name');
        }, 3);

        return response()->json(['review' => $review])->header('Cache-Control', 'no-store, private');
    }

    public function reportSnapshots(Request $request)
    {
        $data = $request->validate(['classroom_id' => 'required|ulid', 'report_period_id' => 'required|ulid', 'subject_code' => 'required|string|max:60']);
        $organization = $request->attributes->get('organization');
        $classroom = Classroom::where('organization_id', $organization->id)->whereKey($data['classroom_id'])->firstOrFail();
        $this->authorizeClassroom($request, $classroom);
        $period = GradeReportPeriod::where('organization_id', $organization->id)->whereKey($data['report_period_id'])->firstOrFail();
        $snapshots = GradeReportSnapshot::where('organization_id', $organization->id)->where('classroom_id', $classroom->id)
            ->where('report_period_id', $period->id)->where('subject_code', $data['subject_code'])
            ->with('review:id,snapshot_id,reviewer_id,decision,reviewed_at')->orderByDesc('version')
            ->get(['id', 'version', 'status', 'subject_code', 'published_by', 'published_at', 'created_at']);
        $canManage = $this->isManager($request) || ($request->attributes->get('membership')?->hasPermission('grades.manage') ?? false);
        $data = $snapshots->map(fn (GradeReportSnapshot $snapshot) => [
            'id' => $snapshot->id, 'version' => $snapshot->version, 'status' => $snapshot->status,
            'subject_code' => $snapshot->subject_code, 'published_by' => $snapshot->published_by,
            'published_at' => $snapshot->published_at, 'created_at' => $snapshot->created_at,
            'review' => $snapshot->review ? [
                'decision' => $snapshot->review->decision, 'reviewer_id' => $snapshot->review->reviewer_id,
                'reviewed_at' => $snapshot->review->reviewed_at,
            ] : null,
            'review_status' => $snapshot->review?->decision ?? 'pending',
            'can_review' => $canManage && (string) $snapshot->published_by !== (string) $request->user()->id && ! $snapshot->review,
        ])->values();

        return response()->json(['data' => $data])->header('Cache-Control', 'no-store, private');
    }

    public function showReportSnapshot(Request $request, string $snapshotId)
    {
        $organization = $request->attributes->get('organization');
        $snapshot = GradeReportSnapshot::where('organization_id', $organization->id)->whereKey($snapshotId)
            ->with(['classroom', 'review:id,snapshot_id,reviewer_id,decision,reason,reviewed_at'])->firstOrFail();
        $this->authorizeClassroom($request, $snapshot->classroom);

        return response()->json(['snapshot' => [
            'id' => $snapshot->id, 'version' => $snapshot->version, 'status' => $snapshot->status,
            'published_at' => $snapshot->published_at, 'report' => $snapshot->report_payload,
            'review' => $snapshot->review ? [
                'decision' => $snapshot->review->decision, 'reason' => $snapshot->review->reason,
                'reviewer_id' => $snapshot->review->reviewer_id, 'reviewed_at' => $snapshot->review->reviewed_at,
            ] : null,
        ]])->header('Cache-Control', 'no-store, private');
    }

    public function exportReportCsv(Request $request, string $snapshotId, AuditLogger $audit)
    {
        $organization = $request->attributes->get('organization');
        $snapshot = GradeReportSnapshot::where('organization_id', $organization->id)->whereKey($snapshotId)
            ->whereHas('review', fn ($query) => $query->where('decision', 'approved'))
            ->with('classroom')->firstOrFail();
        $this->authorizeClassroom($request, $snapshot->classroom);

        return $this->streamReportCsv($snapshot, $snapshot->report_payload, $request, $audit);
    }

    public function exportMyReportCsv(Request $request, string $snapshotId, StudentAccessScope $studentScope, AuditLogger $audit)
    {
        $organization = $request->attributes->get('organization');
        $membership = $request->attributes->get('membership');
        abort_unless(in_array($membership?->role_key, ['student', 'guardian'], true), 403, 'دریافت کارنامه فقط برای دانش‌آموز یا سرپرست مجاز است.');
        $students = $studentScope->forActiveRole($organization->id, $request->user(), $membership)->get(['id']);
        $studentIds = $students->pluck('id');
        abort_if($studentIds->isEmpty(), 404);
        $classroomIds = StudentEnrollment::where('organization_id', $organization->id)->whereIn('student_id', $studentIds)
            ->whereHas('classroom', fn ($query) => $query->where('organization_id', $organization->id))
            ->select('classroom_id')->distinct();
        $snapshot = GradeReportSnapshot::where('organization_id', $organization->id)->whereKey($snapshotId)
            ->where('status', 'published')->whereIn('classroom_id', $classroomIds)
            ->whereHas('review', fn ($query) => $query->where('decision', 'approved'))->firstOrFail();
        $report = $snapshot->report_payload;
        $report['rows'] = collect($report['rows'] ?? [])->whereIn('student_id', $studentIds)->values()->all();
        abort_if($report['rows'] === [], 404);

        return $this->streamReportCsv($snapshot, $report, $request, $audit);
    }

    public function exportReportXlsx(Request $request, string $snapshotId, PersianSpreadsheetExportService $xlsx, AuditLogger $audit)
    {
        $organization = $request->attributes->get('organization');
        $snapshot = GradeReportSnapshot::where('organization_id', $organization->id)->whereKey($snapshotId)
            ->whereHas('review', fn ($query) => $query->where('decision', 'approved'))->with('classroom')->firstOrFail();
        $this->authorizeClassroom($request, $snapshot->classroom);

        return $this->streamReportXlsx($snapshot, $snapshot->report_payload, $request, $audit, $xlsx);
    }

    public function exportMyReportXlsx(Request $request, string $snapshotId, StudentAccessScope $studentScope, PersianSpreadsheetExportService $xlsx, AuditLogger $audit)
    {
        $organization = $request->attributes->get('organization');
        $membership = $request->attributes->get('membership');
        abort_unless(in_array($membership?->role_key, ['student', 'guardian'], true), 403, 'دریافت کارنامه فقط برای دانش‌آموز یا سرپرست مجاز است.');
        $students = $studentScope->forActiveRole($organization->id, $request->user(), $membership)->get(['id']);
        $studentIds = $students->pluck('id');
        abort_if($studentIds->isEmpty(), 404);
        $classroomIds = StudentEnrollment::where('organization_id', $organization->id)->whereIn('student_id', $studentIds)
            ->whereHas('classroom', fn ($query) => $query->where('organization_id', $organization->id))->select('classroom_id')->distinct();
        $snapshot = GradeReportSnapshot::where('organization_id', $organization->id)->whereKey($snapshotId)
            ->where('status', 'published')->whereIn('classroom_id', $classroomIds)
            ->whereHas('review', fn ($query) => $query->where('decision', 'approved'))->firstOrFail();
        $report = $snapshot->report_payload;
        $report['rows'] = collect($report['rows'] ?? [])->whereIn('student_id', $studentIds)->values()->all();
        abort_if($report['rows'] === [], 404);

        return $this->streamReportXlsx($snapshot, $report, $request, $audit, $xlsx);
    }

    private function streamReportXlsx(GradeReportSnapshot $snapshot, array $report, Request $request, AuditLogger $audit, PersianSpreadsheetExportService $xlsx)
    {
        $rows = collect($report['rows'] ?? [])->values();
        abort_if($rows->isEmpty(), 404);
        abort_if($rows->count() > 5000, 422, 'خروجی بیش از ۵۰۰۰ ردیف است؛ گزارش را محدود کنید.');
        $audit->record('gradebook.report.exported_xlsx', $snapshot->organization_id, $snapshot, [
            'version' => $snapshot->version, 'row_count' => $rows->count(), 'actor_role' => $request->attributes->get('membership')?->role_key,
        ]);
        $components = collect($rows->first()['components'] ?? [])->keys()->all();
        $columns = [
            ['key' => 'period', 'label' => 'دوره'], ['key' => 'subject', 'label' => 'درس'],
            ['key' => 'student_name', 'label' => 'نام دانش‌آموز'], ['key' => 'student_number', 'label' => 'شناسه دانش‌آموزی'],
        ];
        foreach ($components as $code) {
            $columns[] = ['key' => 'component_'.$code, 'label' => $rows->first()['components'][$code]['label'] ?? $code];
        }
        $columns[] = ['key' => 'calculated_score', 'label' => 'نمرهٔ نهایی'];
        $columns[] = ['key' => 'pass_status', 'label' => 'وضعیت قبولی'];
        $flatRows = $rows->map(function (array $row) use ($components, $report): array {
            $flat = ['period' => $report['period'] ?? '', 'subject' => $report['subject_name'] ?? $report['subject_code'] ?? '',
                'student_name' => $row['student_name'] ?? '', 'student_number' => $row['student_number'] ?? ''];
            foreach ($components as $code) {
                $score = $row['components'][$code]['score'] ?? null;
                $flat['component_'.$code] = is_numeric($score) ? (float) $score : ($score ?? '');
            }
            $final = $row['calculated_score'] ?? null;
            $flat['calculated_score'] = is_numeric($final) ? (float) $final : ($final ?? '');
            $flat['pass_status'] = ($row['pass_status'] ?? null) === null ? '—' : ($row['pass_status'] ? 'قبول' : 'نیازمند بررسی');

            return $flat;
        })->all();

        return $xlsx->download('کارنامه-نسخه-'.$snapshot->version.'.xlsx', 'کارنامهٔ رسمی · نسخهٔ '.$snapshot->version, $columns, $flatRows);
    }

    private function streamReportCsv(GradeReportSnapshot $snapshot, array $report, Request $request, AuditLogger $audit)
    {
        $rows = collect($report['rows'] ?? [])->values();
        abort_if($rows->isEmpty(), 404);
        $audit->record('gradebook.report.exported_csv', $snapshot->organization_id, $snapshot, [
            'version' => $snapshot->version, 'row_count' => $rows->count(), 'actor_role' => $request->attributes->get('membership')?->role_key,
        ]);
        $components = collect($rows->first()['components'] ?? [])->keys()->all();
        $filename = 'grade-report-v'.$snapshot->version.'-'.$snapshot->id.'.csv';

        return response()->streamDownload(function () use ($rows, $components, $report) {
            $output = fopen('php://output', 'wb');
            fwrite($output, "\xEF\xBB\xBF");
            $headers = ['دوره', 'درس', 'نام دانش‌آموز', 'شناسه دانش‌آموزی', ...array_map(fn ($code) => $report['rows'][0]['components'][$code]['label'] ?? $code, $components), 'نمره نهایی', 'وضعیت قبولی'];
            fputcsv($output, $this->safeCsvRow($headers), ',', '"', '');
            foreach ($rows as $row) {
                $values = [$report['period'] ?? '', $report['subject_code'] ?? '', $row['student_name'] ?? '', $row['student_number'] ?? ''];
                foreach ($components as $code) {
                    $values[] = $row['components'][$code]['score'] ?? '';
                }
                $values[] = $row['calculated_score'] ?? '';
                $values[] = ($row['pass_status'] ?? null) === null ? '' : ($row['pass_status'] ? 'قبول' : 'نیازمند بررسی');
                fputcsv($output, $this->safeCsvRow($values), ',', '"', '');
            }
            fclose($output);
        }, $filename, ['Content-Type' => 'text/csv; charset=UTF-8', 'Cache-Control' => 'no-store, private', 'X-Content-Type-Options' => 'nosniff']);
    }

    private function safeCsvRow(array $values): array
    {
        return array_map(function ($value) {
            $value = (string) ($value ?? '');

            return preg_match('/^[\\s]*[=+@\\-]/u', $value) ? "'".$value : $value;
        }, $values);
    }

    public function myReports(Request $request, StudentAccessScope $studentScope)
    {
        $organization = $request->attributes->get('organization');
        $membership = $request->attributes->get('membership');
        abort_unless(in_array($membership?->role_key, ['student', 'guardian'], true), 403, 'کارنامهٔ شخصی فقط برای دانش‌آموز یا سرپرست در دسترس است.');
        $students = $studentScope->forActiveRole($organization->id, $request->user(), $membership)->get(['id', 'first_name', 'last_name', 'student_number']);
        $studentIds = $students->pluck('id');
        if ($studentIds->isEmpty()) {
            return response()->json(['data' => []])->header('Cache-Control', 'no-store, private');
        }
        $classroomIds = StudentEnrollment::where('organization_id', $organization->id)->whereIn('student_id', $studentIds)
            ->whereHas('classroom', fn ($query) => $query->where('organization_id', $organization->id))
            ->select('classroom_id')->distinct();
        $snapshots = GradeReportSnapshot::where('organization_id', $organization->id)->where('status', 'published')
            ->whereIn('classroom_id', $classroomIds)->whereHas('reportPeriod', fn ($query) => $query->where('organization_id', $organization->id))
            ->whereHas('review', fn ($query) => $query->where('decision', 'approved'))
            ->orderByDesc('published_at')->limit(100)->get();
        $data = $snapshots->map(function (GradeReportSnapshot $snapshot) use ($studentIds) {
            $report = $snapshot->report_payload;
            $report['status'] = 'published';
            $report['rows'] = collect($report['rows'] ?? [])->whereIn('student_id', $studentIds)->values()->all();

            return ['id' => $snapshot->id, 'version' => $snapshot->version, 'published_at' => $snapshot->published_at, 'report' => $report];
        })->values();

        return response()->json(['data' => $data])->header('Cache-Control', 'no-store, private');
    }

    private function resolveReportContext(Request $request): array
    {
        $data = $request->validate(['classroom_id' => 'required|ulid', 'report_period_id' => 'required|ulid', 'subject_code' => 'required|string|max:60']);
        $organization = $request->attributes->get('organization');
        $classroom = Classroom::where('organization_id', $organization->id)->whereKey($data['classroom_id'])->firstOrFail();
        $this->authorizeClassroom($request, $classroom);
        $period = GradeReportPeriod::where('organization_id', $organization->id)->whereKey($data['report_period_id'])->firstOrFail();
        abort_unless($period->academic_year === $classroom->academic_year, 422, 'بازهٔ گزارش و کلاس باید از یک سال تحصیلی باشند.');

        return [$data, $organization, $classroom, $period];
    }

    private function buildReport(Organization $organization, Classroom $classroom, GradeReportPeriod $period, string $subjectCode, bool $lockAssessments = false): array
    {
        $assessmentQuery = GradeAssessment::where('organization_id', $organization->id)->where('classroom_id', $classroom->id)
            ->where('report_period_id', $period->id)->where('subject_code', $subjectCode)->where('status', 'published')
            ->with('policyProfile')->orderBy('component_code')->orderBy('id');
        if ($lockAssessments) {
            $assessmentQuery->lockForUpdate();
        }
        $assessments = $assessmentQuery->get();
        if ($assessments->isEmpty()) {
            return [
                'classroom_id' => $classroom->id, 'report_period_id' => $period->id, 'period' => $period->name,
                'subject_code' => $subjectCode, 'status' => 'no_published_assessments', 'rows' => [],
            ];
        }
        $profileIds = $assessments->pluck('policy_profile_id')->unique();
        abort_if($profileIds->count() !== 1, 409, 'ارزیابی‌های منتشرشده از چند نسخهٔ پروفایل استفاده می‌کنند؛ گزارش ترکیبی تا تعیین نسخهٔ واحد مجاز نیست.');
        $profile = $assessments->first()->policyProfile;
        abort_unless($profile && ($profile->profile_origin !== 'official_candidate' || $profile->verification_status === 'approved'), 409, 'پروفایل رسمی گزارش تأیید معتبر ندارد.');
        abort_if($profile->valid_from && $period->starts_on->lt($profile->valid_from), 409, 'دورهٔ گزارش خارج از اعتبار زمانی پروفایل است.');
        abort_if($profile->valid_until && $period->ends_on->gt($profile->valid_until), 409, 'دورهٔ گزارش خارج از اعتبار زمانی پروفایل است.');
        $components = collect($profile->components)->keyBy('code');
        $entries = GradeEntry::where('organization_id', $organization->id)->whereIn('assessment_id', $assessments->pluck('id'))->get()->groupBy('student_id');
        $students = $this->rosterScope->periodEnrollments($organization->id, $classroom, $period)
            ->get()->pluck('student')->filter()->unique('id')->values();
        $rows = $students->map(function ($student) use ($entries, $assessments, $components, $profile) {
            $studentEntries = $entries->get($student->id, collect());
            $componentResults = [];
            $componentRawScores = [];
            foreach ($components as $code => $component) {
                $componentAssessments = $assessments->where('component_code', $code);
                $componentEntries = $studentEntries->filter(fn (GradeEntry $entry) => $componentAssessments->contains('id', $entry->assessment_id));
                $scoredEntries = $componentEntries->where('mark_status', 'scored');
                $values = $scoredEntries->map(function (GradeEntry $entry) use ($assessments, $profile) {
                    $assessment = $assessments->firstWhere('id', $entry->assessment_id);

                    return (float) $entry->score / (float) $assessment->maximum_score * (float) $profile->score_scale;
                });
                $componentComplete = $componentAssessments->isNotEmpty() && $scoredEntries->count() === $componentAssessments->count();
                $componentRawScores[$code] = $componentComplete ? (float) $values->average() : null;
                $componentResults[$code] = ['label' => $component['label'], 'weight' => (float) $component['weight'], 'score' => $componentComplete ? round($componentRawScores[$code], (int) $profile->precision_digits) : null];
            }
            $missing = collect($componentResults)->filter(fn ($value) => $value['score'] === null)->keys()->values()->all();
            $complete = $missing === [];
            $totalWeight = collect($componentResults)->sum('weight');
            $raw = $complete && $totalWeight > 0 ? collect($componentRawScores)->sum(fn ($value, $code) => $value * (float) $componentResults[$code]['weight']) / $totalWeight : null;
            $score = $raw === null ? null : $this->roundByProfile($raw, $profile);

            return [
                'student_id' => $student->id, 'student_name' => trim($student->first_name.' '.$student->last_name), 'student_number' => $student->student_number,
                'components' => $componentResults, 'missing_components' => $missing, 'calculated_score' => $score,
                'pass_status' => $score === null || $profile->passing_threshold === null ? null : $score >= (float) $profile->passing_threshold,
                'passing_threshold' => $profile->passing_threshold === null ? null : (float) $profile->passing_threshold,
            ];
        })->values()->all();

        return [
            'classroom_id' => $classroom->id, 'report_period_id' => $period->id, 'period' => $period->name,
            'subject_code' => $subjectCode,
            'profile' => [
                'id' => $profile->id, 'code' => $profile->policy_code, 'version' => $profile->version,
                'name' => $profile->name, 'score_scale' => (float) $profile->score_scale,
                'origin' => $profile->profile_origin, 'verification_status' => $profile->verification_status,
                'valid_from' => $profile->valid_from?->format('Y-m-d'), 'valid_until' => $profile->valid_until?->format('Y-m-d'),
                'regulation_reference' => $profile->regulation_reference, 'regulation_version' => $profile->regulation_version,
                'source_document_sha256' => $profile->source_document_sha256, 'verified_at' => $profile->verified_at?->toIso8601String(),
            ],
            'assessment_count' => $assessments->count(), 'status' => 'calculated', 'rows' => $rows,
        ];
    }

    private function roundByProfile(float $value, GradingPolicyProfile $profile): float
    {
        $increment = (float) $profile->rounding_increment;
        $units = $value / $increment;
        $roundedUnits = match ($profile->rounding_mode) {
            'half_down' => round($units, 0, PHP_ROUND_HALF_DOWN),
            'up' => ceil($units - 1e-10),
            'down' => floor($units + 1e-10),
            default => round($units, 0, PHP_ROUND_HALF_UP),
        };

        return round($roundedUnits * $increment, (int) $profile->precision_digits);
    }

    private function presentEntry(GradeEntry $entry): array
    {
        return ['id' => $entry->id, 'student_id' => $entry->student_id, 'score' => $entry->score === null ? null : (float) $entry->score, 'mark_status' => $entry->mark_status, 'teacher_note' => $entry->teacher_note];
    }

    private function authorizePolicyView(Request $request): void
    {
        $membership = $request->attributes->get('membership');
        abort_unless($this->isManager($request) || $membership?->role_key === 'teacher' || ($membership?->hasPermission('grades.manage') ?? false), 403, 'مشاهدهٔ پروفایل نمره‌دهی مجاز نیست.');
    }

    private function authorizePolicyManagement(Request $request): void
    {
        $membership = $request->attributes->get('membership');
        abort_unless($this->isManager($request) || ($membership?->hasPermission('grades.manage') ?? false), 403, 'مدیریت پروفایل نمره‌دهی مجاز نیست.');
    }

    private function authorizeClassroom(Request $request, Classroom $classroom): void
    {
        $membership = $request->attributes->get('membership');
        if ($this->isManager($request) || ($membership?->hasPermission('grades.manage') ?? false)) {
            return;
        }
        abort_unless($membership?->role_key === 'teacher', 403, 'دسترسی دفتر نمره برای نقش شما مجاز نیست.');
        $assigned = $classroom->teachers()->where('users.id', $request->user()->id)->where('users.status', 'active')
            ->whereHas('memberships', fn ($query) => $query->where('organization_id', $classroom->organization_id)->where('role_key', 'teacher')->activeAt())->exists();
        abort_unless($assigned, 403, 'فقط معلم تخصیص‌یافته می‌تواند دفتر نمرهٔ این کلاس را ببیند یا ویرایش کند.');
    }

    private function assignedClassroomIds(Request $request, string $organizationId)
    {
        return Classroom::where('organization_id', $organizationId)->whereHas('teachers', fn ($query) => $query->where('users.id', $request->user()->id)->where('users.status', 'active')->whereHas('memberships', fn ($memberships) => $memberships->where('organization_id', $organizationId)->where('role_key', 'teacher')->activeAt()))->select('id');
    }

    private function isManager(Request $request): bool
    {
        $membership = $request->attributes->get('membership');

        return $request->user()->is_platform_admin || in_array($membership?->role_key, ['organization_admin', 'school_manager'], true);
    }
}
