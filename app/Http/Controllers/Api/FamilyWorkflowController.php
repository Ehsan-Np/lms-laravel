<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Family;
use App\Models\FamilyAppeal;
use App\Models\FamilyChangeRequest;
use App\Models\FamilyDocument;
use App\Models\Student;
use App\Services\AuditLogger;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

class FamilyWorkflowController extends Controller
{
    private const DOCUMENT_TYPES = ['identity', 'birth_certificate', 'guardianship', 'address', 'insurance', 'support', 'other'];

    public function documents(Request $request, string $familyId)
    {
        $family = $this->familyForActor($request, $familyId);

        return response()->json(['data' => $family->documents()->where('organization_id', $family->organization_id)->where(fn ($document) => $document->whereNull('student_id')->orWhereHas('student', fn ($student) => $student->where('organization_id', $family->organization_id)->whereColumn('students.family_id', 'family_documents.family_id')))->with(['student' => fn ($q) => $q->where('organization_id', $family->organization_id)->select(['id', 'organization_id', 'first_name', 'last_name'])])->latest()->get()->map(fn (FamilyDocument $document) => $this->documentPayload($document))])->header('Cache-Control', 'no-store, private');
    }

    public function documentQueue(Request $request)
    {
        $this->authorizeRegistrationManager($request);
        $filters = $request->validate(['status' => 'sometimes|in:pending,accepted,rejected', 'page' => 'sometimes|integer|min:1']);
        $organizationId = $request->attributes->get('organization')->id;
        $documents = FamilyDocument::where('organization_id', $organizationId)->whereHas('family', fn ($q) => $q->where('organization_id', $organizationId))->where(fn ($document) => $document->whereNull('student_id')->orWhereHas('student', fn ($student) => $student->where('organization_id', $organizationId)->whereColumn('students.family_id', 'family_documents.family_id')))->where('review_status', $filters['status'] ?? 'pending')->with(['family' => fn ($q) => $q->where('organization_id', $organizationId)->select(['id', 'organization_id', 'title', 'created_by', 'registration_status']), 'student' => fn ($q) => $q->where('organization_id', $organizationId)->select(['id', 'organization_id', 'first_name', 'last_name']), 'uploader:id,name'])->latest()->paginate(30);

        return response()->json($documents->through(fn (FamilyDocument $document) => $this->documentPayload($document) + ['family' => $document->family?->only(['id', 'title', 'created_by', 'registration_status']), 'uploader_name' => $document->uploader?->name]))->header('Cache-Control', 'no-store, private');
    }

    public function uploadDocument(Request $request, string $familyId, AuditLogger $audit)
    {
        $data = $request->validate(['document_type' => 'required|in:'.implode(',', self::DOCUMENT_TYPES), 'student_id' => 'nullable|ulid', 'file' => 'required|file|mimes:pdf,jpg,jpeg,png|max:10240']);
        $family = Family::where('organization_id', $request->attributes->get('organization')->id)->where('created_by', $request->user()->id)->whereKey($familyId)->firstOrFail();
        abort_unless(in_array($family->registration_status, ['pending', 'changes_requested', 'approved'], true), 409, 'این پرونده در وضعیت بارگذاری مدرک نیست.');
        if (! empty($data['student_id'])) {
            Student::where('organization_id', $family->organization_id)->where('family_id', $family->id)->whereKey($data['student_id'])->firstOrFail();
        }
        $file = $request->file('file');
        $id = (string) Str::ulid();
        $extension = strtolower($file->extension() ?: 'bin');
        $path = "family-documents/{$family->organization_id}/{$family->id}/{$id}.{$extension}";
        $raw = $file->get();
        abort_unless(is_string($raw) && Storage::disk('private')->put($path, Crypt::encryptString($raw)), 500, 'ذخیره‌ی رمزگذاری‌شده‌ی مدرک انجام نشد.');
        unset($raw);
        try {
            $document = DB::transaction(function () use ($request, $family, $data, $file, $id, $path, $audit) {
                $locked = Family::where('organization_id', $family->organization_id)->whereKey($family->id)->lockForUpdate()->firstOrFail();
                abort_unless(in_array($locked->registration_status, ['pending', 'changes_requested', 'approved'], true), 409, 'وضعیت پرونده اجازه‌ی بارگذاری مدرک نمی‌دهد.');
                if (! empty($data['student_id'])) {
                    Student::where('organization_id', $locked->organization_id)->where('family_id', $locked->id)->whereKey($data['student_id'])->firstOrFail();
                }
                $document = FamilyDocument::create(['id' => $id, 'organization_id' => $locked->organization_id, 'family_id' => $locked->id, 'student_id' => $data['student_id'] ?? null, 'uploaded_by' => $request->user()->id, 'document_type' => $data['document_type'], 'disk_path' => $path, 'original_name' => mb_substr(basename($file->getClientOriginalName()), 0, 255), 'mime_type' => $file->getMimeType() ?: 'application/octet-stream', 'size_bytes' => $file->getSize(), 'review_status' => 'pending']);
                $audit->record('family.document_uploaded', $locked->organization_id, $document, ['document_type' => $document->document_type, 'size_bytes' => $document->size_bytes]);

                return $document;
            }, 3);
        } catch (\Throwable $error) {
            Storage::disk('private')->delete($path);
            throw $error;
        }

        return response()->json(['document' => $this->documentPayload($document)], 201)->header('Cache-Control', 'no-store, private');
    }

    public function downloadDocument(Request $request, string $familyId, string $documentId, AuditLogger $audit)
    {
        $family = $this->familyForActor($request, $familyId);
        $document = $family->documents()->where('organization_id', $family->organization_id)->whereKey($documentId)->firstOrFail();
        $audit->record('family.document_downloaded', $family->organization_id, $document, ['document_type' => $document->document_type]);
        abort_unless(Storage::disk('private')->exists($document->disk_path), 404, 'فایل مدرک در دسترس نیست.');
        try {
            $contents = Crypt::decryptString(Storage::disk('private')->get($document->disk_path));
        } catch (\Throwable $error) {
            report($error);
            abort(500, 'رمزگشایی مدرک انجام نشد. با پشتیبانی تماس بگیرید.');
        }

        return response()->streamDownload(function () use ($contents) {
            echo $contents;
        }, $document->original_name, ['Content-Type' => $document->mime_type, 'Cache-Control' => 'no-store, private', 'X-Content-Type-Options' => 'nosniff']);
    }

    public function deleteDocument(Request $request, string $familyId, string $documentId, AuditLogger $audit)
    {
        $organizationId = $request->attributes->get('organization')->id;
        $result = DB::transaction(function () use ($request, $familyId, $documentId, $organizationId, $audit) {
            $family = Family::where('organization_id', $organizationId)->where('created_by', $request->user()->id)->whereKey($familyId)->lockForUpdate()->firstOrFail();
            $document = $family->documents()->where('organization_id', $organizationId)->whereKey($documentId)->lockForUpdate()->firstOrFail();
            abort_unless($document->review_status === 'pending', 409, 'مدرک بررسی‌شده قابل حذف نیست.');
            $queueId = (string) Str::ulid();
            DB::table('attachment_prune_queue')->insert(['id' => $queueId, 'attachment_id' => $document->id, 'disk_path' => $document->disk_path, 'attempts' => 0, 'created_at' => now(), 'updated_at' => now()]);
            $document->delete();
            $audit->record('family.document_deleted', $organizationId, $document, ['document_type' => $document->document_type, 'file_cleanup' => 'queued']);

            return ['document' => $document, 'queue_id' => $queueId];
        }, 3);
        $document = $result['document'];
        $queueId = $result['queue_id'];
        $disk = Storage::disk('private');
        try {
            if (! $disk->exists($document->disk_path) || $disk->delete($document->disk_path)) {
                DB::table('attachment_prune_queue')->where('id', $queueId)->delete();
            }
        } catch (\Throwable $error) {
            logger()->warning('Family document file deletion remains queued for retry', ['document_id' => $document->id, 'exception' => get_class($error)]);
        }
        $queued = DB::table('attachment_prune_queue')->where('id', $queueId)->exists();

        return response()->json(['deleted' => true, 'file_cleanup' => $queued ? 'queued' : 'complete']);
    }

    public function reviewDocument(Request $request, string $documentId, AuditLogger $audit)
    {
        $this->authorizeRegistrationManager($request);
        $data = $request->validate(['status' => 'required|in:accepted,rejected', 'note' => 'nullable|string|max:1000']);
        $organizationId = $request->attributes->get('organization')->id;
        $document = DB::transaction(function () use ($request, $organizationId, $documentId, $data, $audit) {
            $document = FamilyDocument::where('organization_id', $organizationId)->whereHas('family', fn ($family) => $family->where('organization_id', $organizationId))->where(function ($query) use ($organizationId) {
                $query->whereNull('student_id')->orWhereHas('student', fn ($student) => $student->where('organization_id', $organizationId)->whereColumn('students.family_id', 'family_documents.family_id'));
            })->whereKey($documentId)->lockForUpdate()->firstOrFail();
            abort_unless($document->review_status === 'pending', 409, 'این مدرک قبلاً بررسی شده است.');
            $document->update(['review_status' => $data['status'], 'review_note' => $data['note'] ?? null, 'reviewed_by' => $request->user()->id, 'reviewed_at' => now()]);
            $audit->record('family.document_reviewed', $organizationId, $document, ['status' => $data['status'], 'note_present' => ! empty($data['note'])]);

            return $document->fresh();
        }, 3);

        return response()->json(['document' => $this->documentPayload($document)]);
    }

    public function submitAppeal(Request $request, string $familyId, AuditLogger $audit)
    {
        $data = $request->validate(['reason' => 'required|string|min:20|max:4000']);
        $organizationId = $request->attributes->get('organization')->id;
        $appeal = DB::transaction(function () use ($request, $familyId, $organizationId, $data, $audit) {
            $family = Family::where('organization_id', $organizationId)->where('created_by', $request->user()->id)->whereKey($familyId)->lockForUpdate()->firstOrFail();
            abort_unless($family->registration_status === 'changes_requested', 409, 'فقط پرونده‌ی برگشتی برای اصلاح قابل اعتراض است.');
            abort_if($family->appeals()->whereIn('status', ['open', 'in_review'])->exists(), 409, 'برای این پرونده اعتراضِ در حال بررسی ثبت شده است.');
            $appeal = FamilyAppeal::create(['id' => (string) Str::ulid(), 'organization_id' => $organizationId, 'family_id' => $family->id, 'submitted_by' => $request->user()->id, 'reason' => $data['reason'], 'status' => 'open']);
            $audit->record('family.appeal_submitted', $organizationId, $appeal, ['reason_length' => mb_strlen($data['reason'])]);

            return $appeal;
        }, 3);

        return response()->json(['appeal' => $this->appealPayload($appeal)], 201)->header('Cache-Control', 'no-store, private');
    }

    public function myAppeals(Request $request, string $familyId)
    {
        $family = Family::where('organization_id', $request->attributes->get('organization')->id)->where('created_by', $request->user()->id)->whereKey($familyId)->firstOrFail();

        return response()->json(['data' => $family->appeals()->where('organization_id', $family->organization_id)->whereHas('family', fn ($related) => $related->where('organization_id', $family->organization_id))->latest()->get()->map(fn (FamilyAppeal $appeal) => $this->appealPayload($appeal))])->header('Cache-Control', 'no-store, private');
    }

    public function appeals(Request $request)
    {
        $this->authorizeRegistrationManager($request);
        $organizationId = $request->attributes->get('organization')->id;
        $query = FamilyAppeal::where('organization_id', $organizationId)->whereHas('family', fn ($family) => $family->where('organization_id', $organizationId))->with(['family' => fn ($family) => $family->where('organization_id', $organizationId)->select(['id', 'organization_id', 'title', 'created_by', 'registration_status'])])->latest();
        if ($request->filled('status')) {
            $status = $request->validate(['status' => 'in:active,open,in_review,accepted,rejected'])['status'];
            $status === 'active' ? $query->whereIn('status', ['open', 'in_review']) : $query->where('status', $status);
        }

        return response()->json($query->paginate(30)->through(fn (FamilyAppeal $appeal) => $this->appealPayload($appeal, true)))->header('Cache-Control', 'no-store, private');
    }

    public function resolveAppeal(Request $request, string $appealId, AuditLogger $audit)
    {
        $this->authorizeRegistrationManager($request);
        $data = $request->validate(['status' => 'required|in:in_review,accepted,rejected', 'resolution_note' => 'required_if:status,accepted,rejected|nullable|string|min:5|max:1000']);
        $organizationId = $request->attributes->get('organization')->id;
        $appeal = DB::transaction(function () use ($request, $appealId, $audit, $data, $organizationId) {
            $appeal = FamilyAppeal::where('organization_id', $organizationId)->whereHas('family', fn ($family) => $family->where('organization_id', $organizationId))->whereKey($appealId)->lockForUpdate()->firstOrFail();
            abort_unless(in_array($appeal->status, ['open', 'in_review'], true), 409, 'این اعتراض قبلاً تعیین تکلیف شده است.');
            if ($data['status'] === 'in_review') {
                abort_unless($appeal->status === 'open', 409, 'اعتراض در حال بررسی است.');
            }
            $family = Family::where('organization_id', $organizationId)->whereKey($appeal->family_id)->lockForUpdate()->firstOrFail();
            $appeal->update(['status' => $data['status'], 'resolution_note' => $data['status'] === 'in_review' ? null : $data['resolution_note'], 'reviewed_by' => $request->user()->id, 'reviewed_at' => now()]);
            if ($data['status'] === 'accepted' && $family->registration_status === 'changes_requested') {
                $family->update(['registration_status' => 'pending', 'rejection_reason' => null, 'reviewed_at' => null, 'reviewed_by' => null]);
            }
            $event = $data['status'] === 'in_review' ? 'family.appeal_review_started' : 'family.appeal_resolved';
            $audit->record($event, $organizationId, $appeal, ['status' => $data['status'], 'family_returned_to_queue' => $data['status'] === 'accepted']);

            return $appeal->fresh()->load('family:id,title,created_by,registration_status');
        }, 3);

        return response()->json(['appeal' => $this->appealPayload($appeal, true)]);
    }

    public function requestApprovedFamilyChanges(Request $request, string $familyId, AuditLogger $audit)
    {
        $data = $request->validate([
            'reason' => 'required|string|min:5|max:1000', 'students' => 'required|array|min:1|max:8', 'students.*.id' => 'required|ulid|distinct',
            'students.*.first_name' => 'required|string|max:100', 'students.*.last_name' => 'required|string|max:100', 'students.*.birth_date' => 'nullable|date', 'students.*.grade' => 'nullable|string|max:50', 'students.*.gender' => 'nullable|string|max:30',
        ]);
        $organizationId = $request->attributes->get('organization')->id;
        $requestRecord = DB::transaction(function () use ($request, $familyId, $data, $organizationId, $audit) {
            $family = Family::where('organization_id', $organizationId)->where('created_by', $request->user()->id)->whereKey($familyId)->lockForUpdate()->firstOrFail();
            abort_unless($family->registration_status === 'approved', 409, 'اصلاح پس از تأیید فقط برای پرونده‌ی فعال درخواست می‌شود.');
            abort_if($family->changeRequests()->where('organization_id', $organizationId)->whereHas('family', fn ($related) => $related->where('organization_id', $organizationId))->where('status', 'pending')->exists(), 409, 'درخواست اصلاح قبلی هنوز بررسی نشده است.');
            $ids = collect($data['students'])->pluck('id');
            $existing = $family->students()->where('registration_status', 'active')->whereIn('id', $ids)->pluck('id');
            abort_unless($existing->count() === $ids->count(), 422, 'همه‌ی شناسه‌ها باید به دانش‌آموز فعال همین خانواده تعلق داشته باشند.');
            $record = FamilyChangeRequest::create(['id' => (string) Str::ulid(), 'organization_id' => $organizationId, 'family_id' => $family->id, 'submitted_by' => $request->user()->id, 'reason' => $data['reason'], 'proposed_changes' => ['students' => $data['students']], 'status' => 'pending']);
            $audit->record('family.change_requested', $organizationId, $record, ['student_count' => $ids->count()]);

            return $record;
        }, 3);

        return response()->json(['request' => $this->changePayload($requestRecord, true)], 201)->header('Cache-Control', 'no-store, private');
    }

    public function myChangeRequests(Request $request, string $familyId)
    {
        $family = Family::where('organization_id', $request->attributes->get('organization')->id)->where('created_by', $request->user()->id)->whereKey($familyId)->firstOrFail();

        return response()->json(['data' => $family->changeRequests()->where('organization_id', $family->organization_id)->whereHas('family', fn ($related) => $related->where('organization_id', $family->organization_id))->latest()->get()->map(fn (FamilyChangeRequest $item) => $this->changePayload($item, false))])->header('Cache-Control', 'no-store, private');
    }

    public function changeRequests(Request $request)
    {
        $this->authorizeRegistrationManager($request);
        $organizationId = $request->attributes->get('organization')->id;
        $query = FamilyChangeRequest::where('organization_id', $organizationId)->whereHas('family', fn ($family) => $family->where('organization_id', $organizationId))->with(['family' => fn ($family) => $family->where('organization_id', $organizationId)->select(['id', 'organization_id', 'title', 'created_by'])])->latest();
        if ($request->filled('status')) {
            $query->where('status', $request->validate(['status' => 'in:pending,approved,rejected'])['status']);
        }

        return response()->json($query->paginate(30)->through(fn (FamilyChangeRequest $item) => $this->changePayload($item, true)))->header('Cache-Control', 'no-store, private');
    }

    public function resolveChangeRequest(Request $request, string $changeId, AuditLogger $audit)
    {
        $this->authorizeRegistrationManager($request);
        $data = $request->validate(['status' => 'required|in:approved,rejected', 'review_note' => 'nullable|string|max:1000']);
        $organizationId = $request->attributes->get('organization')->id;
        $item = DB::transaction(function () use ($request, $changeId, $data, $organizationId, $audit) {
            $item = FamilyChangeRequest::where('organization_id', $organizationId)->whereHas('family', fn ($family) => $family->where('organization_id', $organizationId))->whereKey($changeId)->lockForUpdate()->firstOrFail();
            abort_unless($item->status === 'pending', 409, 'درخواست اصلاح قبلاً بررسی شده است.');
            $family = Family::where('organization_id', $organizationId)->whereKey($item->family_id)->lockForUpdate()->firstOrFail();
            abort_unless($family->registration_status === 'approved', 409, 'پرونده‌ی خانواده دیگر فعال نیست.');
            if ($data['status'] === 'approved') {
                $proposed = $item->proposed_changes['students'] ?? [];
                $ids = collect($proposed)->pluck('id');
                $students = $family->students()->where('registration_status', 'active')->whereIn('id', $ids)->lockForUpdate()->get()->keyBy('id');
                abort_unless($students->count() === $ids->count(), 409, 'فهرست دانش‌آموزان تغییر کرده است؛ درخواست باید دوباره ثبت شود.');
                foreach ($proposed as $studentData) {
                    $student = $students->get($studentData['id']);
                    $student->update(collect($studentData)->only(['first_name', 'last_name', 'birth_date', 'grade', 'gender'])->all());
                }
            }
            $item->update(['status' => $data['status'], 'review_note' => $data['review_note'] ?? null, 'reviewed_by' => $request->user()->id, 'reviewed_at' => now()]);
            $audit->record('family.change_request_reviewed', $organizationId, $item, ['status' => $data['status'], 'changed_student_count' => $data['status'] === 'approved' ? count($item->proposed_changes['students'] ?? []) : 0]);

            return $item->fresh()->load('family:id,title,created_by');
        }, 3);

        return response()->json(['request' => $this->changePayload($item, true)]);
    }

    private function familyForActor(Request $request, string $familyId): Family
    {
        $organizationId = $request->attributes->get('organization')->id;
        $user = $request->user();
        $membership = $request->attributes->get('membership');
        $query = Family::where('organization_id', $organizationId)->whereKey($familyId);
        if ($user->is_platform_admin || in_array($membership?->role_key, ['organization_admin', 'school_manager'], true) || ($membership?->hasPermission('registrations.approve') ?? false)) {
            return $query->firstOrFail();
        }
        $family = $query->where(function ($familyQuery) use ($user) {
            $familyQuery->where('created_by', $user->id)->orWhereHas('guardians', fn ($guardian) => $guardian->where('user_id', $user->id)->where('is_deceased', false));
        })->firstOrFail();
        if ($membership?->role_key === 'guardian') {
            abort_unless($family->registration_status === 'approved' || $family->created_by === $user->id, 403);
        }

        return $family;
    }

    private function authorizeRegistrationManager(Request $request): void
    {
        $membership = $request->attributes->get('membership');
        abort_unless($request->user()->is_platform_admin || in_array($membership?->role_key, ['organization_admin', 'school_manager'], true) || ($membership?->hasPermission('registrations.approve') ?? false), 403);
    }

    private function documentPayload(FamilyDocument $document): array
    {
        return ['id' => $document->id, 'family_id' => $document->family_id, 'student_id' => $document->student_id, 'student_name' => $document->student ? trim($document->student->first_name.' '.$document->student->last_name) : null, 'document_type' => $document->document_type, 'original_name' => $document->original_name, 'mime_type' => $document->mime_type, 'size_bytes' => $document->size_bytes, 'review_status' => $document->review_status, 'review_note' => $document->review_note, 'reviewed_at' => $document->reviewed_at, 'created_at' => $document->created_at];
    }

    private function appealPayload(FamilyAppeal $appeal, bool $includeFamily = false): array
    {
        $payload = ['id' => $appeal->id, 'family_id' => $appeal->family_id, 'reason' => $appeal->reason, 'status' => $appeal->status, 'resolution_note' => $appeal->resolution_note, 'reviewed_at' => $appeal->reviewed_at, 'created_at' => $appeal->created_at];
        if ($includeFamily) {
            $payload['family'] = $appeal->family?->only(['id', 'title', 'created_by', 'registration_status']);
        }

        return $payload;
    }

    private function changePayload(FamilyChangeRequest $item, bool $includeProposed): array
    {
        $payload = ['id' => $item->id, 'family_id' => $item->family_id, 'reason' => $item->reason, 'status' => $item->status, 'review_note' => $item->review_note, 'created_at' => $item->created_at];
        if ($includeProposed) {
            $payload['proposed_changes'] = $item->proposed_changes;
        }if ($item->relationLoaded('family')) {
            $payload['family'] = $item->family?->only(['id', 'title', 'created_by']);
        }

        return $payload;
    }
}
