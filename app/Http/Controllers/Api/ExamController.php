<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Exam;
use App\Models\ExamAnswer;
use App\Models\ExamAttempt;
use App\Models\ExamQuestion;
use App\Models\ExamQuestionAsset;
use App\Models\FamilyGuardian;
use App\Models\OrganizationMembership;
use App\Models\Student;
use App\Services\AuditLogger;
use App\Services\ExamSpreadsheetImporter;
use App\Services\NotificationDispatcher;
use App\Services\PersianSpreadsheetExportService;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class ExamController extends Controller
{
    public function index(Request $request)
    {
        $org = $request->attributes->get('organization');
        $user = $request->user();
        $membership = $request->attributes->get('membership');
        $student = $membership?->role_key === 'student'
            ? Student::where('organization_id', $org->id)->where('user_id', $user->id)->where('registration_status', 'active')->first()
            : null;
        $query = Exam::where('organization_id', $org->id)->withCount('questions')->latest();
        if ($student) {
            $exams = $query->where('published', true)->get()->filter(function ($exam) use ($student) {
                $audience = $exam->audience ?? [];

                return empty($audience) || in_array($student->id, $audience, true) || in_array($student->grade, $audience, true);
            })->values();
            $exams->each(fn (Exam $exam) => $exam->makeHidden('audience'));

            return response()->json(['data' => $exams]);
        }
        $privileged = $user->is_platform_admin || in_array($membership?->role_key, ['organization_admin', 'school_manager'], true) || ($membership?->hasPermission('exams.manage') ?? false);
        $staff = $privileged || $membership?->role_key === 'teacher';
        if ($staff) {
            if (! $privileged) {
                $query->where('created_by', $user->id);
            }

            return $query->paginate(30);
        }
        $familyIds = FamilyGuardian::where('user_id', $user->id)->where('is_deceased', false)->whereHas('family', fn ($q) => $q->where('organization_id', $org->id)->where('registration_status', 'approved'))->pluck('family_id');
        $children = Student::where('organization_id', $org->id)->whereIn('family_id', $familyIds)->where('registration_status', 'active')->get(['id', 'grade']);
        if ($children->isEmpty()) {
            return response()->json(['data' => []]);
        }
        $ids = $children->pluck('id')->all();
        $grades = $children->pluck('grade')->filter()->unique()->values()->all();
        $exams = $query->where('published', true)->get()->filter(function ($exam) use ($ids, $grades) {
            $audience = $exam->audience ?? [];

            return empty($audience) || count(array_intersect($audience, $ids)) > 0 || count(array_intersect($audience, $grades)) > 0;
        })->values();
        $exams->each(fn (Exam $exam) => $exam->makeHidden('audience'));

        return response()->json(['data' => $exams]);
    }

    public function guestInfo(string $shareToken)
    {
        $exam = $this->findGuestExam($shareToken);
        abort_if($exam->closes_at && now()->gte($exam->closes_at), 410, 'مهلت آزمون پایان یافته است.');

        return response()->json(['exam' => ['title' => $exam->title, 'instructions' => $exam->instructions, 'duration_seconds' => $exam->duration_seconds, 'opens_at' => $exam->opens_at, 'closes_at' => $exam->closes_at, 'question_count' => $exam->questions()->count()], 'guest_access' => true])->header('Cache-Control', 'no-store, private')->header('Referrer-Policy', 'no-referrer');
    }

    public function guestStart(Request $request, string $shareToken, AuditLogger $audit)
    {
        $data = $request->validate(['first_name' => 'required|string|max:100', 'last_name' => 'required|string|max:100']);
        $first = $this->cleanGuestName($data['first_name']);
        $last = $this->cleanGuestName($data['last_name']);
        abort_if($first === '' || $last === '', 422, 'نام و نام خانوادگی را وارد کنید.');
        $rawAttemptToken = Str::random(64);
        $tokenHash = $this->guestAttemptHash($rawAttemptToken);
        $linkHash = $this->guestLinkHash($shareToken);
        $normalized = $this->normalizeGuestIdentity($first.' '.$last);
        [$exam,$attempt] = DB::transaction(function () use ($linkHash, $first, $last, $normalized, $tokenHash, $audit) {
            $exam = Exam::where('guest_link_hash', $linkHash)->where('guest_access_enabled', true)->where('published', true)->whereHas('organization', fn ($q) => $q->where('status', 'active'))->lockForUpdate()->firstOrFail();
            abort_if($exam->opens_at && now()->lt($exam->opens_at), 403, 'آزمون هنوز شروع نشده است.');
            abort_if($exam->closes_at && now()->gte($exam->closes_at), 410, 'مهلت آزمون پایان یافته است.');
            $identityHash = hash_hmac('sha256', $exam->id.'|'.$normalized, (string) config('app.key'));
            $existing = ExamAttempt::where('exam_id', $exam->id)->where('guest_identity_hash', $identityHash)->where('status', 'in_progress')->first();
            abort_if($existing && now()->lt($existing->deadline_at) && (! $exam->closes_at || now()->lt($exam->closes_at)), 409, 'برای این نام یک تلاش فعال وجود دارد؛ آزمون را در همان مرورگر ادامه دهید.');
            if ($existing) {
                $this->finalize($existing, true, $exam->organization_id);
            }
            $count = ExamAttempt::where('exam_id', $exam->id)->where('guest_identity_hash', $identityHash)->count();
            abort_if($count >= $exam->attempt_limit, 403, 'سقف تلاش برای این نام تکمیل شده است.');
            $now = now();
            $deadline = $now->copy()->addSeconds($exam->duration_seconds);
            if ($exam->closes_at && $deadline->gt($exam->closes_at)) {
                $deadline = $exam->closes_at->copy();
            }$questionIds = $exam->questions()->pluck('id')->all();
            abort_if(! $questionIds, 409, 'این آزمون سؤال قابل ارائه ندارد.');
            $questionIds = $exam->shuffle_questions ? $this->secureShuffle($questionIds) : $questionIds;
            $optionOrder = [];
            foreach ($exam->questions as $question) {
                $keys = array_values(array_filter(array_map(fn ($option) => is_array($option) ? ($option['key'] ?? null) : null, $question->options ?? []), fn ($key) => is_string($key)));
                $keys = $exam->shuffle_options && count($keys) > 1 ? $this->secureShuffle($keys) : $keys;
                $optionOrder[$question->id] = $keys;
            }
            $attempt = ExamAttempt::create(['id' => (string) Str::ulid(), 'exam_id' => $exam->id, 'student_id' => null, 'attempt_number' => $count + 1, 'started_at' => $now, 'deadline_at' => $deadline, 'status' => 'in_progress', 'question_order' => $questionIds, 'option_order' => $optionOrder, 'guest_first_name' => $first, 'guest_last_name' => $last, 'guest_identity_hash' => $identityHash, 'guest_attempt_token_hash' => $tokenHash]);
            $audit->record('exam.guest_started', $exam->organization_id, $attempt, ['attempt_number' => $attempt->attempt_number]);

            return [$exam, $attempt];
        }, 3);
        $payload = $this->attemptPayload($exam, $attempt)->getData(true);
        $payload['guest_attempt_token'] = $rawAttemptToken;

        return response()->json($payload, 201)->header('Cache-Control', 'no-store, private')->header('Referrer-Policy', 'no-referrer');
    }

    public function guestAttempt(Request $request, string $attemptId)
    {
        $attempt = $this->findGuestAttempt($request, $attemptId)->load(['exam.questions', 'answers.question']);
        abort_unless($attempt->exam->guest_access_enabled, 410, 'دسترسی مهمان به این آزمون غیرفعال شده است.');
        if ($attempt->status === 'in_progress') {
            return $this->attemptPayload($attempt->exam, $attempt)->header('Cache-Control', 'no-store, private')->header('Referrer-Policy', 'no-referrer');
        }
        $result = ['attempt_id' => $attempt->id, 'status' => $attempt->status, 'submitted_at' => $attempt->submitted_at, 'score' => $attempt->status === 'graded' ? $attempt->score : null];
        if ($attempt->status === 'graded' && $attempt->exam->show_correct_answers_after_submit) {
            $questionMap = $attempt->exam->questions->keyBy('id');
            $result['review'] = $attempt->answers->map(function ($answer) use ($questionMap) {
                $question = $questionMap->get($answer->question_id);

                return ['question_id' => $answer->question_id, 'prompt' => $question?->prompt, 'figures' => $this->figuresForDisplay(data_get($question?->metadata, 'figures', []), $attempt->exam->organization_id, now()->addMinutes(15)), 'answer' => $answer->answer, 'correct_answer' => json_decode($question?->answer_key ?? 'null', true), 'explanation' => data_get($question?->metadata, 'explanation'), 'points_awarded' => $answer->points_awarded];
            });
        }

        return response()->json($result)->header('Cache-Control', 'no-store, private')->header('Referrer-Policy', 'no-referrer');
    }

    public function guestNavigate(Request $request, string $attemptId)
    {
        $data = $request->validate(['action' => 'required|in:next,previous,jump,review,resume', 'question_index' => 'required_if:action,jump|integer|min:0|max:199']);
        $hash = $this->requestGuestAttemptHash($request);

        return $this->moveAttempt($attemptId, $data['action'], isset($data['question_index']) ? (int) $data['question_index'] : null, null, $hash, true);
    }

    public function guestSaveAnswer(Request $request, string $attemptId, AuditLogger $audit)
    {
        $data = $request->validate(['question_id' => 'required|ulid', 'answer' => 'present']);
        $hash = $this->requestGuestAttemptHash($request);
        [$answer,$deadline,$expired,$orgId] = DB::transaction(function () use ($attemptId, $data, $hash) {
            $attempt = ExamAttempt::whereNull('student_id')->whereKey($attemptId)->where('guest_attempt_token_hash', $hash)->lockForUpdate()->with('exam')->firstOrFail();
            abort_unless($attempt->exam->guest_access_enabled, 410, 'دسترسی مهمان به این آزمون غیرفعال شده است.');
            abort_if($attempt->status !== 'in_progress', 409, 'این تلاش دیگر قابل ویرایش نیست.');
            abort_if($attempt->review_mode, 409, 'برای تغییر پاسخ ابتدا از حالت مرور خارج شوید.');
            $deadline = $attempt->deadline_at;
            $orgId = $attempt->exam->organization_id;
            if (now()->gte($deadline) || ($attempt->exam->closes_at && now()->gte($attempt->exam->closes_at))) {
                return [null, $deadline, true, $orgId];
            }abort_unless(($attempt->question_order[(int) $attempt->current_question_index] ?? null) === $data['question_id'], 403, 'فقط سؤال جاری قابل ذخیره است.');
            $question = ExamQuestion::where('exam_id', $attempt->exam_id)->whereKey($data['question_id'])->firstOrFail();
            $value = $data['answer'] ?? '';
            abort_unless($this->answerIsValid($question, $value), 422, 'قالب پاسخ معتبر نیست یا از گزینه‌های این سؤال انتخاب نشده است.');
            $answer = ExamAnswer::where('attempt_id', $attempt->id)->where('question_id', $question->id)->first();
            if ($answer && ! $attempt->exam->allow_answer_change) {
                if ($answer->answer === $value) {
                    return [$answer, $deadline, false, $orgId];
                }abort(409, 'تغییر پاسخ پس از ذخیره برای این آزمون غیرفعال است.');
            }if (! $answer) {
                $answer = ExamAnswer::create(['id' => (string) Str::ulid(), 'attempt_id' => $attempt->id, 'question_id' => $question->id, 'answer' => $value, 'saved_at' => now()]);
            } else {
                $answer->update(['answer' => $value, 'saved_at' => now()]);
            }

            return [$answer, $deadline, false, $orgId];
        }, 3);
        if ($expired) {
            $attempt = ExamAttempt::whereNull('student_id')->whereKey($attemptId)->where('guest_attempt_token_hash', $hash)->with('exam')->firstOrFail();
            $this->finalize($attempt, true, $attempt->exam->organization_id);

            return response()->json(['message' => 'زمان آزمون پایان یافت؛ پاسخ‌های ذخیره‌شده ثبت شدند.', 'status' => 'submitted'], 409);
        }$audit->record('exam.guest_answer_saved', $orgId, $answer->attempt, ['question_id' => $answer->question_id]);

        return response()->json(['saved' => true, 'saved_at' => $answer->saved_at, 'deadline_at' => $deadline])->header('Cache-Control', 'no-store, private');
    }

    public function guestSubmit(Request $request, string $attemptId, AuditLogger $audit)
    {
        $attempt = $this->findGuestAttempt($request, $attemptId)->load(['exam.questions', 'answers.question']);
        abort_unless($attempt->exam->guest_access_enabled, 410, 'دسترسی مهمان به این آزمون غیرفعال شده است.');
        abort_if($attempt->status !== 'in_progress', 409, 'این تلاش قبلاً نهایی شده است.');
        if (! $attempt->exam->allow_skip_unanswered && now()->lt($attempt->deadline_at)) {
            foreach ($attempt->question_order ?? [] as $questionId) {
                abort_unless($this->answerIsPresent($attempt->answers->firstWhere('question_id', $questionId)), 422, 'برای ثبت نهایی باید به همه‌ی سؤال‌ها پاسخ دهید.');
            }
        }$this->finalize($attempt, now()->gte($attempt->deadline_at), $attempt->exam->organization_id);
        $attempt = $attempt->fresh();
        $audit->record('exam.guest_submitted', $attempt->exam->organization_id, $attempt, ['attempt_status' => $attempt->status]);

        return response()->json(['attempt_id' => $attempt->id, 'status' => $attempt->status, 'submitted_at' => $attempt->submitted_at, 'score' => $attempt->status === 'graded' ? $attempt->score : null])->header('Cache-Control', 'no-store, private');
    }

    public function exportResultsXlsx(Request $request, string $examId, PersianSpreadsheetExportService $xlsx, AuditLogger $audit)
    {
        $data = $this->examResultRows($request, $examId);
        $organization = $request->attributes->get('organization');
        $audit->record('exam.results.exported_xlsx', $organization->id, null, ['exam_id' => $examId, 'attempt_count' => count($data['rows'])]);
        $columns = [
            ['key' => 'attempt_id', 'label' => 'شناسه تلاش'], ['key' => 'student_name', 'label' => 'نام دانش‌آموز / مهمان'],
            ['key' => 'attempt_number', 'label' => 'شماره تلاش'], ['key' => 'status', 'label' => 'وضعیت'],
            ['key' => 'score', 'label' => 'نمره'], ['key' => 'submitted_at', 'label' => 'زمان ارسال'],
        ];

        return $xlsx->download('نتایج-آزمون.xlsx', 'نتایج آزمون · '.$data['exam_title'], $columns, $data['rows']);
    }

    public function resultsPrintData(Request $request, string $examId, AuditLogger $audit)
    {
        $data = $this->examResultRows($request, $examId);
        $audit->record('exam.results.print_data_viewed', $request->attributes->get('organization')->id, null, ['exam_id' => $examId, 'attempt_count' => count($data['rows'])]);

        return response()->json(['title' => 'نتایج آزمون · '.$data['exam_title'], 'columns' => [
            ['key' => 'attempt_id', 'label' => 'شناسه تلاش'], ['key' => 'student_name', 'label' => 'نام دانش‌آموز / مهمان'],
            ['key' => 'attempt_number', 'label' => 'شماره تلاش'], ['key' => 'status', 'label' => 'وضعیت'],
            ['key' => 'score', 'label' => 'نمره'], ['key' => 'submitted_at', 'label' => 'زمان ارسال'],
        ], 'rows' => $data['rows']])->header('Cache-Control', 'no-store, private');
    }

    private function examResultRows(Request $request, string $examId): array
    {
        $organization = $request->attributes->get('organization');
        $exam = Exam::where('organization_id', $organization->id)->whereKey($examId)->firstOrFail();
        $this->authorizeExamManager($request, $exam);
        $query = $exam->attempts()->where(function ($attempts) use ($organization) {
            $attempts->whereNull('student_id')->orWhereHas('student', fn ($student) => $student->where('organization_id', $organization->id));
        })->with(['student' => fn ($student) => $student->where('organization_id', $organization->id)->select(['id', 'organization_id', 'first_name', 'last_name', 'student_number'])]);
        $count = (clone $query)->count();
        abort_if($count > 5000, 422, 'گزارش نتایج بیش از ۵۰۰۰ تلاش است؛ آزمون یا بازه را محدود کنید.');
        $rows = $query->latest('submitted_at')->get()->map(fn ($attempt) => [
            'attempt_id' => $attempt->id,
            'student_name' => $attempt->student ? trim($attempt->student->first_name.' '.$attempt->student->last_name).' · '.($attempt->student->student_number ?? '') : 'مهمان: '.trim(($attempt->guest_first_name ?? '').' '.($attempt->guest_last_name ?? '')),
            'attempt_number' => (int) $attempt->attempt_number,
            'status' => $attempt->status,
            'score' => $attempt->score === null ? 'در انتظار تصحیح' : (float) $attempt->score,
            'submitted_at' => $attempt->submitted_at?->toIso8601String(),
        ])->values()->all();

        return ['exam_title' => $exam->title, 'rows' => $rows];
    }

    public function results(Request $request, string $examId)
    {
        $org = $request->attributes->get('organization');
        $exam = Exam::where('organization_id', $org->id)->whereKey($examId)->firstOrFail();
        $this->authorizeExamManager($request, $exam);
        $attempts = $exam->attempts()->where(function ($query) use ($org) {
            $query->whereNull('student_id')->orWhereHas('student', fn ($student) => $student->where('organization_id', $org->id));
        })->with(['student' => fn ($student) => $student->where('organization_id', $org->id)->select(['id', 'organization_id', 'first_name', 'last_name', 'student_number']), 'answers' => fn ($answers) => $answers->whereHas('question', fn ($question) => $question->where('exam_id', $exam->id))->with('question:id,exam_id,prompt,type,points')])->latest('submitted_at')->paginate(50);

        return response()->json(['exam' => ['id' => $exam->id, 'title' => $exam->title], 'attempts' => $attempts])->header('Cache-Control', 'no-store, private');
    }

    public function grade(Request $request, string $attemptId, AuditLogger $audit, NotificationDispatcher $notifications)
    {
        $org = $request->attributes->get('organization');
        $data = $request->validate(['answers' => 'required|array|min:1', 'answers.*.question_id' => 'required|ulid|distinct', 'answers.*.points_awarded' => 'required|numeric|min:0', 'answers.*.feedback' => 'nullable|string|max:4000']);
        $attempt = ExamAttempt::whereKey($attemptId)->whereHas('exam', fn ($q) => $q->where('organization_id', $org->id))->where(fn ($query) => $query->whereNull('student_id')->orWhereHas('student', fn ($student) => $student->where('organization_id', $org->id)))->with(['exam.questions', 'answers.question'])->firstOrFail();
        $attempt->setRelation('answers', $attempt->answers()->whereHas('question', fn ($question) => $question->where('exam_id', $attempt->exam_id))->get());
        $this->authorizeExamManager($request, $attempt->exam);
        abort_unless($attempt->status === 'pending_grading', 409, 'این پاسخ‌نامه در انتظار نمره‌دهی نیست.');
        DB::transaction(function () use ($attempt, $data, $org) {
            $locked = ExamAttempt::whereKey($attempt->id)->whereHas('exam', fn ($query) => $query->where('organization_id', $org->id))->where(fn ($query) => $query->whereNull('student_id')->orWhereHas('student', fn ($student) => $student->where('organization_id', $org->id)))->lockForUpdate()->with(['exam.questions', 'answers.question'])->firstOrFail();
            $locked->setRelation('answers', $locked->answers()->whereHas('question', fn ($question) => $question->where('exam_id', $locked->exam_id))->get());
            abort_unless($locked->status === 'pending_grading', 409);
            $byId = $locked->exam->questions->keyBy('id');
            foreach ($data['answers'] as $entry) {
                $question = $byId->get($entry['question_id']);
                abort_unless($question, 422, 'سؤال به این آزمون تعلق ندارد.');
                abort_if((float) $entry['points_awarded'] > (float) $question->points, 422, 'نمره از سقف سؤال بیشتر است.');
                $answer = $locked->answers->firstWhere('question_id', $question->id);
                if (! $answer) {
                    $answer = ExamAnswer::create(['id' => (string) Str::ulid(), 'attempt_id' => $locked->id, 'question_id' => $question->id, 'answer' => null]);
                }
                $answer->update(['points_awarded' => $entry['points_awarded'], 'feedback' => $entry['feedback'] ?? null]);
            }
            $score = (float) ExamAnswer::where('attempt_id', $locked->id)->whereHas('question', fn ($question) => $question->where('exam_id', $locked->exam_id))->sum('points_awarded');
            $locked->update(['score' => $score, 'status' => 'graded']);
        }, 3);
        $attempt = $attempt->fresh()->load(['student' => fn ($student) => $student->where('organization_id', $org->id)->with(['account', 'family' => fn ($family) => $family->where('organization_id', $org->id)->where('registration_status', 'approved')->with('guardians.user')]), 'exam']);
        $audit->record('exam.graded', $org->id, $attempt, ['grader_id' => $request->user()->id]);
        if ($attempt->student?->account) {
            $notifications->notify($attempt->student->account, $org, 'exam.graded', 'نتیجه‌ی آزمون آماده است', 'نمره و بازخورد آزمون «'.$attempt->exam->title.'» در پنل دانش‌آموز قابل مشاهده است.', ['exam_id' => $attempt->exam_id, 'attempt_id' => $attempt->id], 'student');
        }
        foreach ($attempt->student?->family?->guardians ?? [] as $guardian) {
            if ($guardian->user && ! $guardian->is_deceased) {
                $notifications->notify($guardian->user, $org, 'exam.graded', 'نتیجه‌ی آزمون آماده است', 'نتیجه‌ی آزمون دانش‌آموز در پنل قابل مشاهده است.', ['exam_id' => $attempt->exam_id, 'attempt_id' => $attempt->id, 'student_id' => $attempt->student_id], 'guardian');
            }
        }

        return response()->json(['status' => 'graded', 'score' => $attempt->score]);
    }

    public function create(Request $request, AuditLogger $audit)
    {
        $org = $request->attributes->get('organization');
        $this->requireTeacherOrAdmin($request);
        $data = $request->validate($this->examRules());
        $this->assertQuestionDefinitions($data['questions']);
        $this->assertQuestionAssets($data['questions'], $org->id);
        $exam = $this->persistDraft($data, $org, $request);
        $audit->record('exam.created', $org->id, $exam, ['question_count' => count($data['questions']), 'source' => 'manual']);

        return response()->json(['exam' => $exam->load('questions')], 201);
    }

    public function show(Request $request, string $examId)
    {
        $organizationId = $request->attributes->get('organization')->id;
        $exam = Exam::where('organization_id', $organizationId)->whereKey($examId)->with('questions')->firstOrFail();
        $this->authorizeExamManager($request, $exam);
        $questions = $exam->questions->map(fn (ExamQuestion $question) => [
            'id' => $question->id, 'type' => $question->type, 'prompt' => $question->prompt,
            'options' => $question->options, 'points' => $question->points,
            'answer_key' => json_decode($question->answer_key ?? 'null', true),
            'metadata' => $this->metadataForDisplay($question->metadata, $organizationId, now()->addHours(2)),
        ]);

        return response()->json(['exam' => $exam->makeHidden('questions'), 'questions' => $questions])->header('Cache-Control', 'no-store, private');
    }

    public function update(Request $request, string $examId, AuditLogger $audit)
    {
        $organizationId = $request->attributes->get('organization')->id;
        $data = $request->validate($this->examRules());
        $this->assertQuestionDefinitions($data['questions']);
        $this->assertQuestionAssets($data['questions'], $organizationId, $examId);
        $exam = DB::transaction(function () use ($request, $examId, $organizationId, $data, $audit) {
            $exam = Exam::where('organization_id', $organizationId)->whereKey($examId)->lockForUpdate()->firstOrFail();
            $this->authorizeExamManager($request, $exam);
            abort_if($exam->published || $exam->status !== 'draft', 409, 'فقط پیش‌نویس منتشرنشده قابل ویرایش است.');
            abort_if($exam->attempts()->exists(), 409, 'این آزمون تلاش ثبت‌شده دارد و برای حفظ سوابق قابل ویرایش نیست.');
            $exam->update([
                'title' => $data['title'], 'instructions' => $data['instructions'] ?? null, 'subject_area' => $data['subject_area'] ?? null, 'grade_level' => $data['grade_level'] ?? null, 'academic_track' => $data['academic_track'] ?? null, 'book_code' => $data['book_code'] ?? null, 'school_year' => $data['school_year'] ?? null, 'audience' => $data['audience'] ?? [],
                'opens_at' => $data['opens_at'] ?? null, 'closes_at' => $data['closes_at'] ?? null,
                'duration_seconds' => $data['duration_seconds'], 'attempt_limit' => $data['attempt_limit'] ?? 1,
                'shuffle_questions' => $data['shuffle_questions'] ?? true, 'shuffle_options' => $data['shuffle_options'] ?? true,
                'allow_back_navigation' => $data['allow_back_navigation'] ?? true, 'allow_question_palette' => $data['allow_question_palette'] ?? true,
                'allow_review_before_submit' => $data['allow_review_before_submit'] ?? true, 'allow_skip_unanswered' => $data['allow_skip_unanswered'] ?? true,
                'allow_answer_change' => $data['allow_answer_change'] ?? true, 'show_correct_answers_after_submit' => $data['show_correct_answers_after_submit'] ?? false,
            ]);
            $exam->questions()->delete();
            foreach ($data['questions'] as $index => $question) {
                $answerKey = $question['answer_key'] ?? null;
                $savedQuestion = ExamQuestion::create(['id' => (string) Str::ulid(), 'exam_id' => $exam->id, 'type' => $question['type'], 'prompt' => $question['prompt'], 'options' => $question['options'] ?? null, 'answer_key' => $answerKey === null ? null : json_encode($answerKey, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR), 'points' => $question['points'], 'position' => $index + 1, 'metadata' => $this->metadataForStorage($question['metadata'] ?? null)]);
                $this->attachQuestionAssets($savedQuestion, $question['metadata']['figures'] ?? [], $organizationId);
            }
            $audit->record('exam.draft_updated', $organizationId, $exam, ['question_count' => count($data['questions'])]);

            return $exam->fresh()->load('questions');
        }, 3);

        return response()->json(['exam' => $exam]);
    }

    public function previewImport(Request $request, ExamSpreadsheetImporter $importer)
    {
        $this->requireTeacherOrAdmin($request);
        $request->validate(['file' => 'required|file|mimes:xlsx|max:5120']);
        $parsed = $importer->parse($request->file('file'));
        $settings = $parsed['settings'];
        unset($settings['questions']);

        return response()->json(['settings' => $settings, 'questions' => $parsed['questions'], 'validated' => true])->header('Cache-Control', 'no-store, private');
    }

    public function import(Request $request, AuditLogger $audit, ExamSpreadsheetImporter $importer)
    {
        $org = $request->attributes->get('organization');
        $this->requireTeacherOrAdmin($request);
        $request->validate(['file' => 'required|file|mimes:xlsx|max:5120']);
        $parsed = $importer->parse($request->file('file'));
        $data = $parsed['settings'];
        $data['duration_seconds'] = (int) $data['duration_minutes'] * 60;
        unset($data['duration_minutes']);
        $data = Validator::make($data, $this->examRules())->validate();
        $this->assertQuestionDefinitions($data['questions']);
        $this->assertQuestionAssets($data['questions'], $org->id);
        $exam = $this->persistDraft($data, $org, $request);
        $audit->record('exam.created', $org->id, $exam, ['question_count' => count($data['questions']), 'source' => 'xlsx_import']);

        return response()->json(['exam' => $exam->load('questions'), 'imported_questions' => count($data['questions'])], 201);
    }

    private function assertQuestionAssets(array $questions, string $organizationId, ?string $examId = null): void
    {
        $assetIds = [];
        foreach ($questions as $question) {
            foreach (($question['metadata']['figures'] ?? []) as $figure) {
                if (in_array(($figure['type'] ?? null), ['image', 'media'], true)) {
                    $id = $figure['data']['asset_id'] ?? null;
                    abort_unless(is_string($id), 422, 'هر شکل تصویری باید فایل بارگذاری‌شده داشته باشد.');
                    $assetIds[$id] = true;
                }
            }
        }
        if (! $assetIds) {
            return;
        }
        $assets = ExamQuestionAsset::query()->where('organization_id', $organizationId)->whereIn('id', array_keys($assetIds))->get()->keyBy('id');
        abort_unless($assets->count() === count($assetIds), 422, 'تصویر سؤال در این مدرسه پیدا نشد یا مجوز دسترسی آن معتبر نیست.');
        foreach ($assets as $asset) {
            abort_unless($asset->exam_id === null || $asset->exam_id === $examId, 422, 'تصویر به آزمون دیگری متصل است.');
        }
        foreach ($questions as $question) {
            if (($question['type'] ?? null) === 'hotspot') {
                $hasImage = false;
                foreach (($question['metadata']['figures'] ?? []) as $figure) {
                    if (in_array(($figure['type'] ?? null), ['image', 'media'], true)) {
                        $asset = $assets->get($figure['data']['asset_id'] ?? '');
                        if ($asset && str_starts_with($asset->mime_type, 'image/')) {
                            $hasImage = true;
                            break;
                        }
                    }
                }abort_unless($hasImage, 422, 'سؤال نشان‌گذاری باید یک تصویر امن از همین سازمان داشته باشد.');
            }
        }
    }

    private function attachQuestionAssets(ExamQuestion $question, array $figures, string $organizationId): void
    {
        foreach ($figures as $figure) {
            if (in_array(($figure['type'] ?? null), ['image', 'media'], true)) {
                $id = $figure['data']['asset_id'] ?? null;
                ExamQuestionAsset::query()->where('organization_id', $organizationId)->whereKey($id)->update(['exam_id' => $question->exam_id]);
            }
        }
    }

    private function metadataForStorage(?array $metadata): ?array
    {
        if ($metadata === null) {
            return null;
        }
        if (isset($metadata['figures']) && is_array($metadata['figures'])) {
            $metadata['figures'] = array_map(function ($figure) {
                if (in_array(($figure['type'] ?? null), ['image', 'media'], true)) {
                    $figure['data'] = array_intersect_key($figure['data'] ?? [], array_flip(['asset_id', 'alt', 'media_kind']));
                }

                return $figure;
            }, $metadata['figures']);
        }

        return $metadata;
    }

    private function figuresForDisplay(mixed $figures, string $organizationId, $expiresAt): array
    {
        if (! is_array($figures)) {
            return [];
        }

        return array_map(function ($figure) use ($organizationId, $expiresAt) {
            if (! in_array(($figure['type'] ?? null), ['image', 'media'], true)) {
                return $figure;
            }$id = data_get($figure, 'data.asset_id');
            $asset = is_string($id) ? ExamQuestionAsset::query()->where('organization_id', $organizationId)->whereKey($id)->first() : null;
            if ($asset) {
                $deadline = $expiresAt instanceof \DateTimeInterface ? Carbon::instance($expiresAt) : now()->addMinutes(15);
                if ($deadline->lessThanOrEqualTo(now())) {
                    $deadline = now()->addMinutes(15);
                }$figure['data']['image_url'] = URL::temporarySignedRoute('api.exam-question-assets.show', $deadline, ['asset' => $asset->id]);
                $figure['data']['mime_type'] = $asset->mime_type;
            }

            return $figure;
        }, $figures);
    }

    private function metadataForDisplay(?array $metadata, string $organizationId, $expiresAt): ?array
    {
        if ($metadata === null) {
            return null;
        }if (isset($metadata['figures'])) {
            $metadata['figures'] = $this->figuresForDisplay($metadata['figures'], $organizationId, $expiresAt);
        }

        return $metadata;
    }

    private function examRules(): array
    {
        return [
            'title' => 'required|string|max:200', 'instructions' => 'nullable|string|max:10000', 'subject_area' => 'nullable|string|max:120', 'grade_level' => 'nullable|string|max:40', 'academic_track' => 'nullable|string|max:120', 'book_code' => 'nullable|string|max:24', 'school_year' => 'nullable|string|max:16', 'audience' => 'nullable|array|max:500', 'audience.*' => 'string|max:100', 'opens_at' => 'nullable|date', 'closes_at' => 'nullable|date|after:opens_at',
            'duration_seconds' => 'required|integer|min:60|max:86400', 'attempt_limit' => 'sometimes|integer|min:1|max:10', 'shuffle_questions' => 'sometimes|boolean', 'shuffle_options' => 'sometimes|boolean',
            'allow_back_navigation' => 'sometimes|boolean', 'allow_question_palette' => 'sometimes|boolean', 'allow_review_before_submit' => 'sometimes|boolean', 'allow_skip_unanswered' => 'sometimes|boolean', 'allow_answer_change' => 'sometimes|boolean', 'show_correct_answers_after_submit' => 'sometimes|boolean',
            'questions' => 'required|array|min:1|max:200', 'questions.*.type' => 'required|in:single_choice,multiple_choice,true_false,short_answer,essay,fill_blank,numeric,matching,ordering,hotspot', 'questions.*.prompt' => 'required|string|max:10000',
            'questions.*.options' => 'nullable|array|max:10', 'questions.*.options.*.key' => 'required_with:questions.*.options|string|max:100', 'questions.*.options.*.text' => 'required_with:questions.*.options|string|max:2000', 'questions.*.answer_key' => 'nullable', 'questions.*.points' => 'required|numeric|min:0|max:1000', 'questions.*.metadata' => 'nullable|array:explanation,difficulty,figures,topic,chapter,interaction', 'questions.*.metadata.explanation' => 'nullable|string|max:4000', 'questions.*.metadata.difficulty' => 'nullable|string|in:easy,medium,hard,آسان,متوسط,سخت', 'questions.*.metadata.topic' => 'nullable|string|max:160', 'questions.*.metadata.chapter' => 'nullable|string|max:120', 'questions.*.metadata.interaction' => 'nullable|array:items,hotspots,multiple', 'questions.*.metadata.interaction.items' => 'sometimes|array|max:10', 'questions.*.metadata.interaction.hotspots' => 'sometimes|array|max:20', 'questions.*.metadata.interaction.multiple' => 'sometimes|boolean', 'questions.*.metadata.figures' => 'nullable|array|max:4', 'questions.*.metadata.figures.*.id' => 'required|string|max:64', 'questions.*.metadata.figures.*.type' => 'required|in:geometry,chem_atom,chem_bond,vector,graph,circuit,diagram,image,media', 'questions.*.metadata.figures.*.title' => 'required|string|max:100', 'questions.*.metadata.figures.*.caption' => 'nullable|string|max:240', 'questions.*.metadata.figures.*.data' => 'required|array|max:24', 'questions.*.metadata.figures.*.data.*' => 'nullable',
        ];
    }

    private function assertQuestionDefinitions(array $questions): void
    {
        foreach ($questions as $index => $question) {
            $row = $index + 1;
            $type = $question['type'];
            $options = $question['options'] ?? [];
            $keys = array_map(fn ($option) => $option['key'] ?? null, $options);
            abort_if(count($keys) !== count(array_unique($keys)), 422, "کلید گزینه‌های سؤال {$row} تکراری است.");
            $answer = $question['answer_key'] ?? null;
            foreach (($question['metadata']['figures'] ?? []) as $figure) {
                $figureData = $figure['data'] ?? null;
                abort_unless(is_array($figureData), 422, "داده‌های شکل سؤال {$row} معتبر نیست.");
                if (($figure['type'] ?? null) === 'diagram') {
                    $elements = $figureData['elements'] ?? [];
                    abort_unless(is_array($elements) && array_is_list($elements) && count($elements) <= 40, 422, "اجزای بوم رسم سؤال {$row} معتبر نیست.");
                    $allowedElements = ['line', 'arrow', 'rect', 'circle', 'ellipse', 'triangle', 'polygon', 'text', 'axes', 'grid'];
                    foreach ($elements as $element) {
                        abort_unless(is_array($element) && in_array($element['type'] ?? null, $allowedElements, true), 422, "نوع شکل در بوم سؤال {$row} معتبر نیست.");
                        foreach (['x', 'y', 'w', 'h'] as $coordinate) {
                            abort_unless(isset($element[$coordinate]) && is_numeric($element[$coordinate]) && is_finite((float) $element[$coordinate]) && abs((float) $element[$coordinate]) <= 600, 422, "مختصات شکل سؤال {$row} معتبر نیست.");
                        }foreach (['label', 'points'] as $textKey) {
                            if (isset($element[$textKey])) {
                                abort_unless(is_string($element[$textKey]) && mb_strlen($element[$textKey]) <= 240, 422, "متن شکل سؤال {$row} معتبر نیست.");
                            }
                        }foreach (['color', 'fill'] as $colorKey) {
                            if (isset($element[$colorKey])) {
                                abort_unless($element[$colorKey] === 'none' || preg_match('/^#[0-9a-fA-F]{6}$/', $element[$colorKey]), 422, "رنگ شکل سؤال {$row} معتبر نیست.");
                            }
                        }
                    }
                } else {
                    foreach ($figureData as $key => $value) {
                        if ($value === null) {
                            continue;
                        }abort_unless(is_scalar($value) && mb_strlen((string) $value) <= 240, 422, "مقدار شکل سؤال {$row} بیش از حد مجاز یا نامعتبر است.");
                    }if (in_array(($figure['type'] ?? null), ['image', 'media'], true)) {
                        abort_unless(isset($figureData['asset_id']) && is_string($figureData['asset_id']) && preg_match('/^[0-9A-HJKMNP-TV-Z]{26}$/i', $figureData['asset_id']), 422, "شناسه تصویر سؤال {$row} معتبر نیست.");
                    }
                }
            }
            if (in_array($type, ['matching', 'ordering', 'hotspot'], true)) {
                $this->assertInteractiveQuestion($question, $row);
            }
            if ($type === 'numeric') {
                abort_unless(is_array($answer) && array_key_exists('value', $answer) && is_numeric($answer['value']) && is_finite((float) $answer['value']), 422, "کلید پاسخ عددی سؤال {$row} باید عدد باشد.");
                $tolerance = $answer['tolerance'] ?? 0;
                abort_unless(is_numeric($tolerance) && is_finite((float) $tolerance) && (float) $tolerance >= 0 && (float) $tolerance <= 1000000000, 422, "دامنه خطای سؤال عددی {$row} معتبر نیست.");
                $units = $answer['accepted_units'] ?? [];
                abort_unless(is_array($units) && array_is_list($units) && count($units) <= 6 && count(array_filter($units, 'is_string')) === count($units), 422, "واحدهای قابل قبول سؤال عددی {$row} معتبر نیستند.");
            }

            if (in_array($type, ['single_choice', 'multiple_choice'], true)) {
                abort_if(count($options) < 2, 422, "سؤال {$row} باید دست‌کم دو گزینه داشته باشد.");
                $allowed = array_values(array_filter($keys, 'is_string'));
                if ($type === 'single_choice') {
                    abort_unless(is_string($answer), 422, "کلید پاسخ سؤال {$row} باید یک حرف گزینه باشد.");
                } else {
                    abort_unless(is_array($answer) && array_is_list($answer) && count($answer) <= 10 && count(array_filter($answer, 'is_string')) === count($answer), 422, "کلید پاسخ چندگزینه‌ای سؤال {$row} قالب معتبری ندارد.");
                }$answers = $type === 'multiple_choice' ? $answer : [$answer];
                abort_if(! $answers || count($answers) !== count(array_unique($answers)) || array_diff($answers, $allowed), 422, "کلید پاسخ سؤال {$row} با گزینه‌های آن سازگار نیست.");
                if ($type === 'single_choice') {
                    abort_if(count($answers) !== 1, 422, "سؤال تک‌گزینه‌ای {$row} باید دقیقاً یک پاسخ صحیح داشته باشد.");
                }
            } elseif (in_array($type, ['matching', 'ordering', 'hotspot'], true)) {/* structure and answer map were validated by assertInteractiveQuestion above. */
            } elseif ($type === 'true_false') {
                abort_unless(in_array($answer, ['true', 'false', true, false, 1, 0, '1', '0'], true), 422, "پاسخ سؤال درست/نادرست {$row} معتبر نیست.");
            } elseif ($type === 'essay') {
                abort_if($answer !== null && $answer !== '', 422, "پاسخ تشریحی سؤال {$row} باید خالی باشد.");
            } elseif ($type === 'numeric') {/* validated above; numeric items are auto-graded with their configured tolerance/unit. */
            } else {
                abort_unless(is_string($answer) && trim($answer) !== '', 422, "کلید پاسخ سؤال {$row} خالی است.");
            }
        }
    }

    private function persistDraft(array $data, object $org, Request $request): Exam
    {
        return DB::transaction(function () use ($data, $org, $request) {
            $exam = Exam::create(['id' => (string) Str::ulid(), 'organization_id' => $org->id, 'created_by' => $request->user()->id, 'title' => $data['title'], 'instructions' => $data['instructions'] ?? null, 'subject_area' => $data['subject_area'] ?? null, 'grade_level' => $data['grade_level'] ?? null, 'academic_track' => $data['academic_track'] ?? null, 'book_code' => $data['book_code'] ?? null, 'school_year' => $data['school_year'] ?? null, 'audience' => $data['audience'] ?? [], 'opens_at' => $data['opens_at'] ?? null, 'closes_at' => $data['closes_at'] ?? null, 'duration_seconds' => $data['duration_seconds'], 'attempt_limit' => $data['attempt_limit'] ?? 1, 'shuffle_questions' => $data['shuffle_questions'] ?? true, 'shuffle_options' => $data['shuffle_options'] ?? true, 'allow_back_navigation' => $data['allow_back_navigation'] ?? true, 'allow_question_palette' => $data['allow_question_palette'] ?? true, 'allow_review_before_submit' => $data['allow_review_before_submit'] ?? true, 'allow_skip_unanswered' => $data['allow_skip_unanswered'] ?? true, 'allow_answer_change' => $data['allow_answer_change'] ?? true, 'show_correct_answers_after_submit' => $data['show_correct_answers_after_submit'] ?? false, 'published' => false, 'status' => 'draft']);
            foreach ($data['questions'] as $index => $q) {
                $answerKey = $q['answer_key'] ?? null;
                $question = ExamQuestion::create(['id' => (string) Str::ulid(), 'exam_id' => $exam->id, 'type' => $q['type'], 'prompt' => $q['prompt'], 'options' => $q['options'] ?? null, 'answer_key' => $answerKey === null ? null : json_encode($answerKey, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR), 'points' => $q['points'], 'position' => $index + 1, 'metadata' => $this->metadataForStorage($q['metadata'] ?? null)]);
                $this->attachQuestionAssets($question, $q['metadata']['figures'] ?? [], $org->id);
            }

            return $exam;
        }, 3);
    }

    public function publish(Request $request, string $examId, AuditLogger $audit, NotificationDispatcher $notifications)
    {
        $org = $request->attributes->get('organization');
        $exam = DB::transaction(function () use ($request, $examId, $org, $audit) {
            $exam = Exam::where('organization_id', $org->id)->whereKey($examId)->lockForUpdate()->firstOrFail();
            $this->authorizeExamManager($request, $exam);
            abort_if($exam->published || $exam->status !== 'draft', 409, 'این آزمون قبلاً منتشر شده است.');
            abort_if($exam->questions()->count() < 1, 422, 'آزمون باید دست‌کم یک سؤال داشته باشد.');
            $exam->update(['published' => true, 'status' => 'published']);
            $audit->record('exam.published', $org->id, $exam);

            return $exam->fresh();
        }, 3);
        $audience = $exam->audience ?? [];
        Student::where('organization_id', $org->id)->where('registration_status', 'active')->with(['account', 'family' => fn ($family) => $family->where('organization_id', $org->id)->where('registration_status', 'approved')->with('guardians.user')])->chunkById(100, function ($students) use ($exam, $audience, $org, $notifications) {
            foreach ($students as $student) {
                if (! empty($audience) && ! in_array($student->id, $audience, true) && ! in_array($student->grade, $audience, true)) {
                    continue;
                }
                if ($student->account) {
                    $notifications->notify($student->account, $org, 'exam.published', 'آزمون جدید: '.$exam->title, 'آزمون منتشر شد. زمان و دستورالعمل را در پنل آزمون بررسی کنید.', ['exam_id' => $exam->id], 'student');
                }
                foreach ($student->family?->guardians ?? [] as $guardian) {
                    if ($guardian->user && ! $guardian->is_deceased) {
                        $notifications->notify($guardian->user, $org, 'exam.published', 'آزمون جدید برای دانش‌آموز', 'یک آزمون جدید منتشر شده است؛ جزئیات در پنل دانش‌آموز/والدین موجود است.', ['exam_id' => $exam->id, 'student_id' => $student->id], 'guardian');
                    }
                }
            }
        });

        return response()->json(['exam' => $exam]);
    }

    public function setGuestAccess(Request $request, string $examId, AuditLogger $audit)
    {
        $enabled = (bool) $request->validate(['enabled' => 'required|boolean'])['enabled'];
        $org = $request->attributes->get('organization');
        [$exam,$token,$cancelled] = DB::transaction(function () use ($org, $examId, $enabled, $request, $audit) {
            $exam = Exam::where('organization_id', $org->id)->whereKey($examId)->lockForUpdate()->firstOrFail();
            $this->authorizeExamManager($request, $exam);
            $token = null;
            $cancelled = 0;
            if ($enabled) {
                abort_unless($exam->published, 409, 'برای فعال‌کردن لینک مهمان، آزمون را ابتدا منتشر کنید.');
                abort_if($exam->questions()->count() < 1, 409, 'آزمون بدون سؤال قابل اشتراک نیست.');
                $token = $exam->guest_access_enabled && $exam->guest_link_token ? $exam->guest_link_token : Str::random(64);
                $exam->update(['guest_access_enabled' => true, 'guest_link_token' => $token, 'guest_link_hash' => $this->guestLinkHash($token)]);
            } else {
                $exam->update(['guest_access_enabled' => false, 'guest_link_token' => null, 'guest_link_hash' => null]);
                $cancelled = ExamAttempt::where('exam_id', $exam->id)->whereNull('student_id')->where('status', 'in_progress')->update(['status' => 'cancelled', 'guest_attempt_token_hash' => null, 'updated_at' => now()]);
            }$audit->record('exam.guest_access_updated', $org->id, $exam, ['enabled' => $enabled, 'cancelled_attempts' => $cancelled]);

            return [$exam->fresh(), $token, $cancelled];
        }, 3);

        return response()->json(['exam_id' => $exam->id, 'guest_access_enabled' => $exam->guest_access_enabled, 'cancelled_attempts' => $cancelled, 'share_url' => $exam->guest_access_enabled && $token ? url('/exams/share/'.$token) : null]);
    }

    public function myGuardianAttempts(Request $request)
    {
        $organizationId = $request->attributes->get('organization')->id;
        abort_unless($request->attributes->get('membership')?->role_key === 'guardian', 403, 'این فهرست فقط برای سرپرست فعال است.');
        $familyIds = FamilyGuardian::query()
            ->where('user_id', $request->user()->id)
            ->where('is_deceased', false)
            ->whereHas('family', fn ($query) => $query->where('organization_id', $organizationId)->where('registration_status', 'approved'))
            ->pluck('family_id');
        $studentIds = Student::where('organization_id', $organizationId)
            ->where('registration_status', 'active')
            ->whereIn('family_id', $familyIds)
            ->pluck('id');

        $attempts = ExamAttempt::query()
            ->whereIn('student_id', $studentIds)
            ->whereHas('exam', fn ($query) => $query->where('organization_id', $organizationId))
            ->with(['exam:id,title,show_correct_answers_after_submit', 'student:id,first_name,last_name'])
            ->latest('started_at')
            ->paginate(30);
        $attempts->getCollection()->transform(fn (ExamAttempt $attempt) => [
            'id' => $attempt->id,
            'exam_id' => $attempt->exam_id,
            'exam_title' => $attempt->exam?->title,
            'student_name' => trim(($attempt->student?->first_name ?? '').' '.($attempt->student?->last_name ?? '')),
            'attempt_number' => $attempt->attempt_number,
            'status' => $attempt->status,
            'started_at' => $attempt->started_at,
            'deadline_at' => $attempt->deadline_at,
            'submitted_at' => $attempt->submitted_at,
            'score' => $attempt->status === 'graded' ? $attempt->score : null,
            'result_available' => $attempt->status === 'graded' && $attempt->exam?->show_correct_answers_after_submit,
        ]);

        return response()->json($attempts)->header('Cache-Control', 'no-store, private');
    }

    public function myAttempts(Request $request)
    {
        $organizationId = $request->attributes->get('organization')->id;
        $student = Student::where('organization_id', $organizationId)
            ->where('user_id', $request->user()->id)
            ->where('registration_status', 'active')
            ->firstOrFail();

        $attempts = ExamAttempt::query()
            ->where('student_id', $student->id)
            ->whereHas('exam', fn ($query) => $query->where('organization_id', $organizationId))
            ->with('exam:id,title,show_correct_answers_after_submit')
            ->latest('started_at')
            ->paginate(30);

        $attempts->getCollection()->transform(fn (ExamAttempt $attempt) => [
            'id' => $attempt->id,
            'exam_id' => $attempt->exam_id,
            'exam_title' => $attempt->exam?->title,
            'attempt_number' => $attempt->attempt_number,
            'status' => $attempt->status,
            'started_at' => $attempt->started_at,
            'deadline_at' => $attempt->deadline_at,
            'submitted_at' => $attempt->submitted_at,
            'score' => $attempt->status === 'graded' ? $attempt->score : null,
            'result_available' => $attempt->status === 'graded' && $attempt->exam?->show_correct_answers_after_submit,
        ]);

        return response()->json($attempts)->header('Cache-Control', 'no-store, private');
    }

    public function myAttempt(Request $request, string $attemptId)
    {
        $organizationId = $request->attributes->get('organization')->id;
        $userId = $request->user()->id;
        $attempt = ExamAttempt::query()
            ->whereKey($attemptId)
            ->whereHas('exam', fn ($query) => $query->where('organization_id', $organizationId))
            ->where(function ($query) use ($organizationId, $userId) {
                $query->whereHas('student', fn ($student) => $student->where('organization_id', $organizationId)->where('registration_status', 'active')->where('user_id', $userId))
                    ->orWhereHas('student', fn ($student) => $student->where('organization_id', $organizationId)->where('registration_status', 'active')->whereHas('family', fn ($family) => $family->where('organization_id', $organizationId)->where('registration_status', 'approved')->whereHas('guardians', fn ($guardian) => $guardian->where('user_id', $userId)->where('is_deceased', false))));
            })
            ->with('exam:id,organization_id,title,show_correct_answers_after_submit')
            ->firstOrFail();
        $attempt->setRelation('answers', $attempt->answers()->whereHas('question', fn ($question) => $question->where('exam_id', $attempt->exam_id))->with('question:id,exam_id,prompt,type,points,answer_key,metadata')->get());
        $reveal = $attempt->status === 'graded' && $attempt->exam->show_correct_answers_after_submit;

        return response()->json(['attempt' => ['id' => $attempt->id, 'status' => $attempt->status, 'started_at' => $attempt->started_at, 'deadline_at' => $attempt->deadline_at, 'submitted_at' => $attempt->submitted_at, 'score' => $attempt->status === 'graded' ? $attempt->score : null, 'answers' => $attempt->answers->map(fn ($a) => ['question_id' => $a->question_id, 'prompt' => $a->question?->prompt, 'figures' => $this->figuresForDisplay(data_get($a->question?->metadata, 'figures', []), $attempt->exam->organization_id, now()->addMinutes(15)), 'answer' => $a->answer, 'points_awarded' => $attempt->status === 'graded' ? $a->points_awarded : null, 'feedback' => $attempt->status === 'graded' ? $a->feedback : null, 'correct_answer' => $reveal ? json_decode($a->question?->answer_key, true) : null, 'explanation' => $reveal ? data_get($a->question?->metadata, 'explanation') : null])]])->header('Cache-Control', 'no-store, private');
    }

    public function start(Request $request, string $examId, AuditLogger $audit)
    {
        $org = $request->attributes->get('organization');
        $student = Student::where('organization_id', $org->id)->where('user_id', $request->user()->id)->where('registration_status', 'active')->firstOrFail();
        $exam = Exam::where('organization_id', $org->id)->whereKey($examId)->where('published', true)->firstOrFail();
        abort_if($exam->opens_at && now()->lt($exam->opens_at), 403, 'آزمون هنوز شروع نشده است.');
        abort_if($exam->closes_at && now()->gte($exam->closes_at), 403, 'مهلت آزمون پایان یافته است.');
        $audience = $exam->audience ?? [];
        abort_unless(empty($audience) || in_array($student->id, $audience, true) || in_array($student->grade, $audience, true), 403, 'شما در فهرست شرکت‌کنندگان این آزمون نیستید.');

        $attempt = DB::transaction(function () use ($exam, $student, $org) {
            $lockedExam = Exam::where('organization_id', $org->id)->whereKey($exam->id)->lockForUpdate()->firstOrFail();
            abort_unless($lockedExam->published, 404);
            abort_if($lockedExam->opens_at && now()->lt($lockedExam->opens_at), 403, 'آزمون هنوز شروع نشده است.');
            abort_if($lockedExam->closes_at && now()->gte($lockedExam->closes_at), 403, 'مهلت آزمون پایان یافته است.');
            $lockedAudience = $lockedExam->audience ?? [];
            abort_unless(empty($lockedAudience) || in_array($student->id, $lockedAudience, true) || in_array($student->grade, $lockedAudience, true), 403, 'شما در فهرست شرکت‌کنندگان این آزمون نیستید.');
            $existing = ExamAttempt::where('exam_id', $lockedExam->id)->where('student_id', $student->id)->where('status', 'in_progress')->lockForUpdate()->first();
            if ($existing) {
                return $existing;
            }
            $count = ExamAttempt::where('exam_id', $lockedExam->id)->where('student_id', $student->id)->count();
            abort_if($count >= $lockedExam->attempt_limit, 403, 'سقف دفعات شرکت در آزمون تکمیل شده است.');
            $now = now();
            $deadline = $now->copy()->addSeconds($lockedExam->duration_seconds);
            if ($lockedExam->closes_at && $deadline->greaterThan($lockedExam->closes_at)) {
                $deadline = $lockedExam->closes_at->copy();
            }
            $questionIds = $lockedExam->questions()->pluck('id')->all();
            if (! $questionIds) {
                abort(409, 'این آزمون دیگر سؤال قابل ارائه ندارد.');
            }$questionIds = $lockedExam->shuffle_questions ? $this->secureShuffle($questionIds) : $questionIds;
            $optionOrder = [];
            foreach ($lockedExam->questions as $question) {
                $keys = array_values(array_filter(array_map(fn ($option) => is_array($option) ? ($option['key'] ?? null) : null, $question->options ?? []), fn ($key) => is_string($key)));
                $keys = $lockedExam->shuffle_options && count($keys) > 1 ? $this->secureShuffle($keys) : $keys;
                $optionOrder[$question->id] = $keys;
            }

            return ExamAttempt::create(['id' => (string) Str::ulid(), 'exam_id' => $lockedExam->id, 'student_id' => $student->id, 'attempt_number' => $count + 1, 'started_at' => $now, 'deadline_at' => $deadline, 'status' => 'in_progress', 'question_order' => $questionIds, 'option_order' => $optionOrder]);
        }, 3);
        $audit->record('exam.started', $org->id, $attempt, ['exam_id' => $exam->id, 'student_id' => $student->id]);

        return $this->attemptPayload($exam, $attempt);
    }

    public function navigate(Request $request, string $attemptId)
    {
        $data = $request->validate(['action' => 'required|in:next,previous,jump,review,resume', 'question_index' => 'required_if:action,jump|integer|min:0|max:199']);
        $student = Student::where('organization_id', $request->attributes->get('organization')->id)->where('user_id', $request->user()->id)->where('registration_status', 'active')->firstOrFail();

        return $this->moveAttempt($attemptId, $data['action'], isset($data['question_index']) ? (int) $data['question_index'] : null, $student->id, null, false, $request->attributes->get('organization')->id);
    }

    public function saveAnswer(Request $request, string $attemptId, AuditLogger $audit)
    {
        $tenantId = $request->attributes->get('organization')->id;
        $student = Student::where('organization_id', $tenantId)->where('user_id', $request->user()->id)->where('registration_status', 'active')->firstOrFail();
        $data = $request->validate(['question_id' => 'required|ulid', 'answer' => 'present']);
        [$answer,$deadline,$expired,$organizationId] = DB::transaction(function () use ($student, $attemptId, $data, $tenantId) {
            $attempt = ExamAttempt::where('student_id', $student->id)->whereKey($attemptId)->whereHas('exam', fn ($q) => $q->where('organization_id', $tenantId))->lockForUpdate()->with('exam')->firstOrFail();
            abort_if($attempt->status !== 'in_progress', 409, 'این تلاش دیگر قابل ویرایش نیست.');
            abort_if($attempt->review_mode, 409, 'برای تغییر پاسخ ابتدا از حالت مرور خارج شوید.');
            $deadline = $attempt->deadline_at;
            $organizationId = $attempt->exam->organization_id;
            if (now()->greaterThanOrEqualTo($deadline) || ($attempt->exam->closes_at && now()->greaterThanOrEqualTo($attempt->exam->closes_at))) {
                return [null, $deadline, true, $organizationId];
            }
            abort_unless(in_array($data['question_id'], $attempt->question_order ?? [], true), 404);
            abort_unless(($attempt->question_order[(int) $attempt->current_question_index] ?? null) === $data['question_id'], 403, 'فقط سؤال جاری قابل ذخیره است.');
            $question = ExamQuestion::where('exam_id', $attempt->exam_id)->whereKey($data['question_id'])->firstOrFail();
            $value = $data['answer'] ?? '';
            if (! $this->answerIsValid($question, $value)) {
                throw ValidationException::withMessages(['answer' => 'قالب پاسخ معتبر نیست یا از گزینه‌های این سؤال انتخاب نشده است.']);
            }
            $answer = ExamAnswer::where('attempt_id', $attempt->id)->where('question_id', $question->id)->first();
            if ($answer && ! $attempt->exam->allow_answer_change) {
                if ($answer->answer === $value) {
                    return [$answer, $deadline, false, $organizationId];
                }abort(409, 'تغییر پاسخ پس از ذخیره برای این آزمون غیرفعال است.');
            }if (! $answer) {
                $answer = ExamAnswer::create(['id' => (string) Str::ulid(), 'attempt_id' => $attempt->id, 'question_id' => $question->id, 'answer' => $value, 'saved_at' => now()]);
            } else {
                $answer->update(['answer' => $value, 'saved_at' => now()]);
            }

            return [$answer, $deadline, false, $organizationId];
        }, 3);
        if ($expired) {
            $attempt = ExamAttempt::where('student_id', $student->id)->whereKey($attemptId)->whereHas('exam', fn ($q) => $q->where('organization_id', $tenantId))->with('exam')->firstOrFail();
            $this->finalize($attempt, true, $tenantId);

            return response()->json(['message' => 'زمان آزمون پایان یافته؛ پاسخ‌های ذخیره‌شده ثبت شدند.', 'status' => 'submitted'], 409);
        }
        $audit->record('exam.answer_saved', $organizationId, $answer->attempt, ['question_id' => $answer->question_id]);

        return response()->json(['saved' => true, 'saved_at' => $answer->saved_at, 'deadline_at' => $deadline]);
    }

    public function submit(Request $request, string $attemptId, AuditLogger $audit, NotificationDispatcher $notifications)
    {
        $tenantId = $request->attributes->get('organization')->id;
        $student = Student::where('organization_id', $tenantId)->where('user_id', $request->user()->id)->where('registration_status', 'active')->firstOrFail();
        $attempt = ExamAttempt::where('student_id', $student->id)->whereKey($attemptId)->whereHas('exam', fn ($q) => $q->where('organization_id', $tenantId))->with(['exam.questions', 'answers.question'])->firstOrFail();
        abort_if($attempt->status !== 'in_progress', 409, 'این تلاش قبلاً نهایی شده است.');
        if (! $attempt->exam->allow_skip_unanswered && now()->lt($attempt->deadline_at)) {
            foreach ($attempt->question_order ?? [] as $questionId) {
                abort_unless($this->answerIsPresent($attempt->answers->firstWhere('question_id', $questionId)), 422, 'برای ثبت نهایی باید به همه‌ی سؤال‌ها پاسخ دهید.');
            }
        }
        $this->finalize($attempt, now()->greaterThanOrEqualTo($attempt->deadline_at), $tenantId);
        $attempt = $attempt->fresh()->load(['student' => fn ($student) => $student->where('organization_id', $tenantId)->with(['account', 'family' => fn ($family) => $family->where('organization_id', $tenantId)->where('registration_status', 'approved')->with('guardians.user')]), 'exam']);
        $audit->record('exam.submitted', $attempt->exam->organization_id, $attempt, ['auto_submitted' => now()->greaterThanOrEqualTo($attempt->deadline_at)]);
        if ($attempt->status === 'graded') {
            if ($attempt->student?->account) {
                $notifications->notify($attempt->student->account, $attempt->exam->organization, 'exam.graded', 'نتیجه‌ی آزمون آماده است', 'نتیجه‌ی آزمون «'.$attempt->exam->title.'» در پنل دانش‌آموز قابل مشاهده است.', ['exam_id' => $attempt->exam_id, 'attempt_id' => $attempt->id], 'student');
            }
            foreach ($attempt->student?->family?->guardians ?? [] as $guardian) {
                if ($guardian->user && ! $guardian->is_deceased) {
                    $notifications->notify($guardian->user, $attempt->exam->organization, 'exam.graded', 'نتیجه‌ی آزمون آماده است', 'نتیجه‌ی آزمون دانش‌آموز در پنل والدین قابل مشاهده است.', ['exam_id' => $attempt->exam_id, 'attempt_id' => $attempt->id, 'student_id' => $attempt->student_id], 'guardian');
                }
            }
        } else {
            $teachers = OrganizationMembership::where('organization_id', $attempt->exam->organization_id)->activeAt()->whereHas('user', fn ($q) => $q->where('status', 'active'))->where('role_key', 'teacher')->with('user')->get()->pluck('user')->filter()->unique('id');
            foreach ($teachers as $teacher) {
                $notifications->notify($teacher, $attempt->exam->organization, 'exam.pending_grading', 'پاسخ‌نامه در انتظار نمره‌دهی است', 'یک پاسخ‌نامه‌ی تشریحی برای بررسی ارسال شده است.', ['exam_id' => $attempt->exam_id, 'attempt_id' => $attempt->id], 'teacher');
            }
        }

        return response()->json(['status' => $attempt->status, 'score' => $attempt->score, 'submitted_at' => $attempt->submitted_at]);
    }

    public function finalize(ExamAttempt $attempt, bool $timedOut = false, ?string $organizationId = null): void
    {
        DB::transaction(function () use ($attempt, $organizationId) {
            $query = ExamAttempt::whereKey($attempt->id);
            if ($organizationId !== null) {
                $query->whereHas('exam', fn ($exam) => $exam->where('organization_id', $organizationId))->where(fn ($attemptQuery) => $attemptQuery->whereNull('student_id')->orWhereHas('student', fn ($student) => $student->where('organization_id', $organizationId)));
            }
            $locked = $query->lockForUpdate()->with(['exam.questions', 'answers.question'])->firstOrFail();
            if ($locked->status !== 'in_progress') {
                return;
            }
            $total = 0.0;
            $needsManual = false;
            foreach ($locked->exam->questions as $question) {
                $answer = $locked->answers->firstWhere('question_id', $question->id);
                if (! $answer) {
                    continue;
                }
                $totalPoints = (float) $question->points;
                if (in_array($question->type, ['essay'], true)) {
                    $needsManual = true;

                    continue;
                }
                $key = $question->answer_key;
                if ($key === null) {
                    $needsManual = true;

                    continue;
                }
                $decoded = json_decode($key, true);
                $given = $answer->answer;
                if ($question->type === 'numeric') {
                    $correct = $this->numericAnswerIsCorrect($given, is_array($decoded) ? $decoded : []);
                } elseif ($question->type === 'matching') {
                    $correct = is_array($decoded) && is_array($given) && $this->normalizeMap($decoded) === $this->normalizeMap($given);
                } elseif ($question->type === 'ordering') {
                    $correct = is_array($decoded) && array_is_list($decoded) && is_array($given) && array_is_list($given) && $decoded === $given;
                } elseif ($question->type === 'hotspot') {
                    $correct = is_array($decoded) ? is_array($given) && array_is_list($given) && $this->normalize($decoded) === $this->normalize($given) : is_string($given) && mb_strtolower(trim($decoded)) === mb_strtolower(trim($given));
                } else {
                    $correct = is_array($decoded) ? $this->normalize($decoded) === $this->normalize(is_array($given) ? $given : [$given]) : mb_strtolower(trim((string) $decoded)) === mb_strtolower(trim(is_array($given) ? implode(',', $given) : (string) $given));
                }
                if ($correct) {
                    $answer->update(['points_awarded' => $totalPoints]);
                    $total += $totalPoints;
                } else {
                    $answer->update(['points_awarded' => 0]);
                }
            }
            $locked->update(['status' => $needsManual ? 'pending_grading' : 'graded', 'submitted_at' => now(), 'score' => $needsManual ? null : $total]);
        }, 3);
    }

    private function findGuestExam(string $shareToken): Exam
    {
        abort_unless(preg_match('/^[A-Za-z0-9_-]{24,128}$/', $shareToken), 404);
        $hash = $this->guestLinkHash($shareToken);

        return Exam::where('guest_link_hash', $hash)->where('guest_access_enabled', true)->where('published', true)->whereHas('organization', fn ($q) => $q->where('status', 'active'))->firstOrFail();
    }

    private function findGuestAttempt(Request $request, string $attemptId): ExamAttempt
    {
        $hash = $this->requestGuestAttemptHash($request);

        return ExamAttempt::whereNull('student_id')->whereKey($attemptId)->where('guest_attempt_token_hash', $hash)->firstOrFail();
    }

    private function requestGuestAttemptHash(Request $request): string
    {
        $token = (string) $request->header('X-Exam-Attempt-Token', '');
        abort_unless(preg_match('/^[A-Za-z0-9_-]{40,128}$/', $token), 401, 'مجوز ادامه‌ی آزمون نامعتبر یا منقضی است.');

        return $this->guestAttemptHash($token);
    }

    private function guestLinkHash(string $token): string
    {
        return hash_hmac('sha256', 'exam-link:'.$token, (string) config('app.key'));
    }

    private function guestAttemptHash(string $token): string
    {
        return hash_hmac('sha256', 'exam-attempt:'.$token, (string) config('app.key'));
    }

    private function cleanGuestName(string $value): string
    {
        return trim(preg_replace('/\\s+/u', ' ', preg_replace('/[\\x00-\\x1F\\x7F]/u', ' ', $value) ?? '') ?? '');
    }

    private function normalizeGuestIdentity(string $value): string
    {
        return mb_strtolower(str_replace(['ي', 'ك'], ['ی', 'ک'], $this->cleanGuestName($value)), 'UTF-8');
    }

    private function secureShuffle(array $values): array
    {
        for ($i = count($values) - 1; $i > 0; $i--) {
            $j = random_int(0, $i);
            [$values[$i],$values[$j]] = [$values[$j], $values[$i]];
        }

        return $values;
    }

    private function answerIsPresent(?ExamAnswer $answer): bool
    {
        if (! $answer) {
            return false;
        }$value = $answer->answer;
        if (is_array($value)) {
            if (! $value) {
                return false;
            }$question = $answer->question;
            if ($question?->type === 'matching') {
                return count($value) === count(data_get($question->metadata, 'interaction.items', []));
            }if ($question?->type === 'ordering') {
                return count($value) === count($question->options ?? []);
            }

            return count($value) > 0;
        }

        return is_string($value) && trim($value) !== '';
    }

    private function answerIsValid(ExamQuestion $question, mixed $value): bool
    {
        if ($value === '' || $value === null) {
            return true;
        }
        $keys = array_values(array_filter(array_map(fn ($option) => is_array($option) ? ($option['key'] ?? null) : null, $question->options ?? []), fn ($key) => is_string($key)));
        if ($question->type === 'multiple_choice' || $question->type === 'ordering') {
            if (! is_array($value) || ! array_is_list($value) || count($value) > count($keys) || count(array_filter($value, 'is_string')) !== count($value)) {
                return false;
            }

            return count($value) === count(array_unique($value)) && count(array_diff($value, $keys)) === 0;
        }
        if ($question->type === 'hotspot') {
            $hotspots = data_get($question->metadata, 'interaction.hotspots', []);
            $ids = array_values(array_filter(array_map(fn ($spot) => is_array($spot) ? ($spot['id'] ?? null) : null, $hotspots), fn ($id) => is_string($id)));
            if ((bool) data_get($question->metadata, 'interaction.multiple', false)) {
                return is_array($value) && array_is_list($value) && count($value) <= count($ids) && count(array_filter($value, 'is_string')) === count($value) && count($value) === count(array_unique($value)) && ! array_diff($value, $ids);
            }

            return is_string($value) && in_array($value, $ids, true);
        }
        if ($question->type === 'matching') {
            if (! is_array($value) || array_is_list($value) || count($value) > 10) {
                return false;
            }
            $items = data_get($question->metadata, 'interaction.items', []);
            $itemKeys = array_values(array_filter(array_map(fn ($item) => is_array($item) ? ($item['key'] ?? null) : null, $items), fn ($key) => is_string($key)));
            $answers = array_values($value);

            return count(array_filter($value, 'is_string')) === count($value) && ! array_diff(array_keys($value), $itemKeys) && ! array_diff($answers, $keys) && count($answers) === count(array_unique($answers));
        }
        if ($keys) {
            return is_string($value) && in_array($value, $keys, true);
        }

        return is_string($value) && mb_strlen($value) <= 20000;
    }

    private function assertInteractiveQuestion(array $question, int $row): void
    {
        $options = $question['options'] ?? [];
        $optionKeys = array_values(array_filter(array_map(fn ($option) => is_array($option) ? ($option['key'] ?? null) : null, $options), 'is_string'));
        $answer = $question['answer_key'] ?? null;
        if ($question['type'] === 'hotspot') {
            $hasImage = false;
            foreach (($question['metadata']['figures'] ?? []) as $figure) {
                if (in_array(($figure['type'] ?? null), ['image', 'media'], true) && is_string($figure['data']['asset_id'] ?? null)) {
                    $hasImage = true;
                    break;
                }
            }abort_unless($hasImage, 422, "سؤال نشان‌گذاری {$row} به تصویر پیوست‌شده نیاز دارد.");
            $spots = data_get($question, 'metadata.interaction.hotspots');
            abort_unless(is_array($spots) && array_is_list($spots) && count($spots) >= 2 && count($spots) <= 20, 422, "نقاط فعال سؤال تصویری {$row} باید ۲ تا ۲۰ ناحیه باشند.");
            $ids = [];
            foreach ($spots as $spot) {
                abort_unless(is_array($spot) && isset($spot['id'],$spot['label'],$spot['x'],$spot['y']) && is_string($spot['id']) && preg_match('/^[A-Za-z0-9_-]{1,24}$/', $spot['id']) && is_string($spot['label']) && trim($spot['label']) !== '' && mb_strlen($spot['label']) <= 80 && is_numeric($spot['x']) && is_numeric($spot['y']) && (float) $spot['x'] >= 0 && (float) $spot['x'] <= 100 && (float) $spot['y'] >= 0 && (float) $spot['y'] <= 100 && is_numeric($spot['radius'] ?? 5) && (float) ($spot['radius'] ?? 5) >= 2 && (float) ($spot['radius'] ?? 5) <= 10, 422, "مختصات یکی از نواحی سؤال {$row} معتبر نیست.");
                $ids[] = $spot['id'];
            }
            abort_unless(count($ids) === count(array_unique($ids)), 422, "شناسهٔ ناحیه‌های سؤال {$row} تکراری است.");
            $multiple = (bool) data_get($question, 'metadata.interaction.multiple', false);
            if ($multiple) {
                abort_unless(is_array($answer) && array_is_list($answer) && count($answer) >= 1 && count($answer) <= count($ids) && count($answer) === count(array_unique($answer)) && ! array_diff($answer, $ids), 422, "کلید پاسخ چندناحیه‌ای {$row} معتبر نیست.");
            } else {
                abort_unless(is_string($answer) && in_array($answer, $ids, true), 422, "کلید پاسخ نشان‌گذاری {$row} معتبر نیست.");
            }

            return;
        }
        abort_unless(count($options) >= 2 && count($options) <= 10 && count($optionKeys) === count($options) && count($optionKeys) === count(array_unique($optionKeys)), 422, "گزینه‌های سؤال تعاملی {$row} باید ۲ تا ۱۰ کلید یکتا داشته باشند.");
        if ($question['type'] === 'ordering') {
            abort_unless(is_array($answer) && array_is_list($answer) && count($answer) === count($optionKeys) && count($answer) === count(array_unique($answer)) && ! array_diff($answer, $optionKeys), 422, "ترتیب پاسخ سؤال {$row} باید همهٔ گزینه‌ها را دقیقاً یک بار شامل شود.");

            return;
        }
        $items = data_get($question, 'metadata.interaction.items');
        abort_unless(is_array($items) && array_is_list($items) && count($items) >= 2 && count($items) <= 10, 422, "دو سوی سؤال جورکردنی {$row} معتبر نیست.");
        $itemKeys = [];
        foreach ($items as $item) {
            abort_unless(is_array($item) && isset($item['key'],$item['text']) && is_string($item['key']) && preg_match('/^[A-Za-z0-9_-]{1,24}$/', $item['key']) && is_string($item['text']) && trim($item['text']) !== '' && mb_strlen($item['text']) <= 1000, 422, "عبارت‌های ستون سؤال {$row} معتبر نیستند.");
            $itemKeys[] = $item['key'];
        }
        abort_unless(count($itemKeys) === count(array_unique($itemKeys)), 422, "کلیدهای سؤال جورکردنی {$row} تکراری‌اند.");
        abort_unless(is_array($answer) && ! array_is_list($answer) && count($answer) === count($itemKeys) && ! array_diff(array_keys($answer), $itemKeys) && ! array_diff(array_values($answer), $optionKeys) && count(array_values($answer)) === count(array_unique(array_values($answer))), 422, "کلید جورکردن سؤال {$row} باید هر مورد را به یک گزینهٔ یکتا وصل کند.");
    }

    private function interactionForAttempt(ExamQuestion $question): array
    {
        if (! in_array($question->type, ['matching', 'ordering', 'hotspot'], true)) {
            return [];
        }
        if ($question->type === 'matching') {
            return ['items' => data_get($question->metadata, 'interaction.items', [])];
        }
        if ($question->type === 'hotspot') {
            return ['multiple' => (bool) data_get($question->metadata, 'interaction.multiple', false), 'hotspots' => array_map(fn ($spot, $index) => ['id' => $spot['id'], 'x' => $spot['x'], 'y' => $spot['y'], 'radius' => $spot['radius'] ?? 5, 'number' => $index + 1], data_get($question->metadata, 'interaction.hotspots', []), array_keys(data_get($question->metadata, 'interaction.hotspots', [])))];
        }

        return [];
    }

    private function normalizeMap(array $values): array
    {
        $normalized = [];
        foreach ($values as $key => $value) {
            $normalized[mb_strtolower(trim((string) $key))] = mb_strtolower(trim((string) $value));
        }ksort($normalized);

        return $normalized;
    }

    private function normalize(array $values): array
    {
        $values = array_map(fn ($v) => mb_strtolower(trim((string) $v)), $values);
        sort($values);

        return $values;
    }

    private function numericAnswerIsCorrect(mixed $given, array $key): bool
    {
        if (! is_string($given) || ! isset($key['value']) || ! is_numeric($key['value'])) {
            return false;
        }
        $digits = ['۰' => '0', '۱' => '1', '۲' => '2', '۳' => '3', '۴' => '4', '۵' => '5', '۶' => '6', '۷' => '7', '۸' => '8', '۹' => '9', '٠' => '0', '١' => '1', '٢' => '2', '٣' => '3', '٤' => '4', '٥' => '5', '٦' => '6', '٧' => '7', '٨' => '8', '٩' => '9', '٫' => '.', '−' => '-', '٬' => ''];
        $input = strtr(trim($given), $digits);
        $input = preg_replace('/×\s*10\s*\^\s*([+-]?\d+)/u', 'e$1', $input) ?? $input;
        if (! preg_match('/^\s*([+-]?(?:\d+(?:[.,]\d*)?|[.,]\d+)(?:[eE][+-]?\d+)?)\s*(.*?)\s*$/u', $input, $match)) {
            return false;
        }
        $number = (float) str_replace(',', '.', $match[1]);
        if (! is_finite($number)) {
            return false;
        }
        $accepted = array_values(array_filter(array_map(fn ($unit) => mb_strtolower(trim((string) $unit)), array_merge((array) ($key['accepted_units'] ?? []), isset($key['unit']) && trim((string) $key['unit']) !== '' ? [(string) $key['unit']] : []))));
        $givenUnit = mb_strtolower(trim($match[2] ?? ''));
        if ($accepted && ! in_array($givenUnit, $accepted, true)) {
            return false;
        }

        return abs($number - (float) $key['value']) <= (float) ($key['tolerance'] ?? 0);
    }

    private function attemptPayload(Exam $exam, ExamAttempt $attempt)
    {
        $orderedIds = $attempt->question_order ?? [];
        $total = count($orderedIds);
        abort_if($total < 1, 409, 'این آزمون سؤال قابل ارائه ندارد.');
        $index = max(0, min((int) $attempt->current_question_index, $total - 1));
        $questionId = $orderedIds[$index] ?? null;
        $question = ExamQuestion::where('exam_id', $exam->id)->whereKey($questionId)->firstOrFail();
        $attempt->setRelation('answers', $attempt->answers()->whereHas('question', fn ($query) => $query->where('exam_id', $exam->id))->with('question')->get());
        $saved = $attempt->answers->firstWhere('question_id', $question->id);
        $answeredIds = $attempt->answers->filter(fn ($answer) => $this->answerIsPresent($answer))->pluck('question_id')->all();
        $palette = [];
        if ($exam->allow_question_palette || ($attempt->review_mode && $exam->allow_review_before_submit)) {
            foreach ($orderedIds as $position => $id) {
                $palette[] = ['index' => $position, 'number' => $position + 1, 'answered' => in_array($id, $answeredIds, true), 'current' => $position === $index];
            }
        }
        $options = $question->options ?? [];
        $optionOrder = $attempt->option_order[$question->id] ?? [];
        if ($optionOrder && is_array($options)) {
            $indexed = [];
            foreach ($options as $item) {
                if (is_array($item) && isset($item['key'])) {
                    $indexed[$item['key']] = $item;
                }
            }$options = array_values(array_filter(array_map(fn ($key) => $indexed[$key] ?? null, $optionOrder)));
        }
        $canNext = $index < $total - 1 && ($exam->allow_skip_unanswered || $this->answerIsPresent($saved));
        $payload = ['attempt_id' => $attempt->id, 'exam' => ['id' => $exam->id, 'title' => $exam->title, 'instructions' => $exam->instructions], 'started_at' => $attempt->started_at, 'deadline_at' => $attempt->deadline_at, 'server_time' => now(), 'question_index' => $index, 'question_number' => $index + 1, 'total_questions' => $total, 'questions' => [['id' => $question->id, 'type' => $question->type, 'prompt' => $question->prompt, 'options' => $options, 'points' => $question->points, 'figures' => $this->figuresForDisplay(data_get($question->metadata, 'figures', []), $exam->organization_id, $attempt->deadline_at), 'topic' => data_get($question->metadata, 'topic'), 'interaction' => $this->interactionForAttempt($question)]], 'saved_answer' => $saved?->answer, 'navigation' => ['allow_back' => $exam->allow_back_navigation, 'allow_palette' => $exam->allow_question_palette, 'allow_review' => $exam->allow_review_before_submit, 'review_mode' => (bool) $attempt->review_mode, 'allow_skip_unanswered' => $exam->allow_skip_unanswered, 'allow_answer_change' => $exam->allow_answer_change, 'can_previous' => $exam->allow_back_navigation && $index > 0, 'can_next' => $canNext, 'can_review' => $exam->allow_review_before_submit && $index === $total - 1, 'answered_questions' => count($answeredIds)], 'question_palette' => $palette];

        return response()->json($payload)->header('Cache-Control', 'no-store, private')->header('Referrer-Policy', 'no-referrer');
    }

    private function moveAttempt(string $attemptId, string $action, ?int $targetIndex, ?string $studentId, ?string $guestHash, bool $guest, ?string $organizationId = null)
    {
        $attempt = DB::transaction(function () use ($attemptId, $action, $targetIndex, $studentId, $guestHash, $guest, $organizationId) {
            $query = ExamAttempt::whereKey($attemptId)->lockForUpdate();
            if ($guest) {
                $query->whereNull('student_id')->where('guest_attempt_token_hash', $guestHash);
            } else {
                $query->where('student_id', $studentId)->whereHas('exam', fn ($exam) => $exam->where('organization_id', $organizationId));
            }
            $attempt = $query->firstOrFail();
            $attempt->load(['exam.questions', 'answers.question']);
            $exam = $attempt->exam;
            abort_if($attempt->status !== 'in_progress', 409, 'این تلاش دیگر قابل جابه‌جایی نیست.');
            if ($guest) {
                abort_unless($exam->guest_access_enabled, 410, 'دسترسی مهمان به این آزمون غیرفعال شده است.');
            }
            abort_if(now()->gte($attempt->deadline_at) || ($exam->closes_at && now()->gte($exam->closes_at)), 409, 'مهلت آزمون پایان یافته است.');
            $ids = $attempt->question_order ?? [];
            $last = count($ids) - 1;
            abort_if($last < 0, 409, 'سؤالی برای نمایش وجود ندارد.');
            $current = max(0, min((int) $attempt->current_question_index, $last));
            $next = $current;
            if ($action === 'review') {
                abort_unless($exam->allow_review_before_submit, 403, 'مرور نهایی برای این آزمون غیرفعال است.');
                abort_unless($current === $last, 409, 'مرور نهایی فقط پس از رسیدن به آخرین سؤال در دسترس است.');
                $next = $last;
                $attempt->review_mode = true;
            } elseif ($action === 'next') {
                abort_if($current >= $last, 409, 'سؤال بعدی وجود ندارد.');
                $currentAnswered = $this->answerIsPresent($attempt->answers->firstWhere('question_id', $ids[$current]));
                abort_unless($exam->allow_skip_unanswered || $currentAnswered, 422, 'پیش از رفتن به سؤال بعد، پاسخ این سؤال را ثبت کنید.');
                $next = $current + 1;
            } elseif ($action === 'previous') {
                abort_unless($exam->allow_back_navigation, 403, 'بازگشت به سؤال قبل برای این آزمون غیرفعال است.');
                abort_if($current === 0, 409, 'این اولین سؤال است.');
                $next = $current - 1;
            } elseif ($action === 'resume') {
                abort_unless($attempt->review_mode, 409, 'تلاش در حالت مرور نهایی نیست.');
                $attempt->review_mode = false;
                $next = $current;
            } else {
                abort_unless($exam->allow_question_palette || ($attempt->review_mode && $exam->allow_review_before_submit), 403, 'پرش به سؤال دیگر برای این آزمون غیرفعال است.');
                abort_unless($targetIndex !== null && $targetIndex <= $last, 422, 'شماره سؤال معتبر نیست.');
                if ($targetIndex > $current && ! $attempt->review_mode && ! $exam->allow_skip_unanswered) {
                    for ($i = $current; $i < $targetIndex; $i++) {
                        abort_unless($this->answerIsPresent($attempt->answers->firstWhere('question_id', $ids[$i])), 422, 'برای عبور از سؤال‌های بدون پاسخ، ابتدا به آن‌ها پاسخ دهید.');
                    }
                }
                $next = $targetIndex;
            }
            $attempt->update(['current_question_index' => $next, 'review_mode' => $attempt->review_mode]);

            return $attempt->fresh(['exam', 'answers']);
        }, 3);

        return $this->attemptPayload($attempt->exam, $attempt);
    }

    private function authorizeExamManager(Request $request, Exam $exam): void
    {
        $membership = $request->attributes->get('membership');
        $user = $request->user();
        $privileged = $user->is_platform_admin || in_array($membership?->role_key, ['organization_admin', 'school_manager'], true) || ($membership?->hasPermission('exams.manage') ?? false);
        $ownerTeacher = $membership?->role_key === 'teacher' && $exam->created_by === $user->id;
        abort_unless($privileged || $ownerTeacher, 403, 'فقط سازنده‌ی آزمون یا مدیر مجاز می‌تواند این کار را انجام دهد.');
    }

    private function requireTeacherOrAdmin(Request $request): void
    {
        $membership = $request->attributes->get('membership');
        abort_unless($request->user()->is_platform_admin || in_array($membership?->role_key, ['organization_admin', 'school_manager', 'teacher'], true) || ($membership?->hasPermission('exams.manage') ?? false), 403);
    }
}
