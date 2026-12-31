<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Family;
use App\Models\FamilyDocument;
use App\Models\FamilyGuardian;
use App\Models\Organization;
use App\Models\OtpChallenge;
use App\Models\Student;
use App\Models\User;
use App\Services\AuditLogger;
use App\Services\IdentityHasher;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class FamilyRegistrationController extends Controller
{
    public function submit(Request $request, IdentityHasher $hasher, AuditLogger $audit)
    {
        if ($request->has('payload')) {
            try {
                $payload = json_decode((string) $request->input('payload'), true, 512, JSON_THROW_ON_ERROR);
            } catch (\JsonException) {
                throw ValidationException::withMessages(['payload' => 'داده‌های فرم معتبر نیستند.']);
            }
            if (! is_array($payload)) {
                throw ValidationException::withMessages(['payload' => 'داده‌های فرم معتبر نیستند.']);
            }
            $request->merge($payload);
        }
        $data = $request->validate([
            'challenge_id' => 'required|ulid', 'organization_slug' => 'required|string|max:120',
            'parent.name' => 'required|string|max:200', 'parent.national_id' => 'required|string|max:20', 'parent.phone' => 'required|string|max:30', 'parent.relationship' => 'required|in:father,mother,guardian', 'parent.is_deceased' => 'sometimes|boolean',
            'second_parent.name' => 'required|string|max:200', 'second_parent.national_id' => 'required|string|max:20', 'second_parent.phone' => 'nullable|required_unless:second_parent.is_deceased,true|string|max:30', 'second_parent.relationship' => 'required|in:father,mother,guardian', 'second_parent.is_deceased' => 'required|boolean',
            'guardian' => 'nullable|array', 'guardian.name' => 'nullable|required_if:second_parent.is_deceased,true|string|max:200', 'guardian.national_id' => 'nullable|required_if:second_parent.is_deceased,true|string|max:20', 'guardian.phone' => 'nullable|required_if:second_parent.is_deceased,true|string|max:30', 'guardian.relationship' => 'nullable|required_if:second_parent.is_deceased,true|string|max:80',
            'students' => 'required|array|min:1|max:8', 'students.*.first_name' => 'required|string|max:100', 'students.*.last_name' => 'required|string|max:100',
            'students.*.national_id' => 'nullable|string|max:20', 'students.*.student_number' => 'nullable|string|max:80', 'students.*.birth_date' => 'nullable|date', 'students.*.grade' => 'nullable|string|max:50', 'students.*.gender' => 'nullable|string|max:30',
            'students.*.health_profile' => 'nullable|array:conditions,notes,emergency_contact', 'students.*.health_profile.conditions' => 'nullable|array|max:30', 'students.*.health_profile.conditions.*' => 'required|array:name,severity,notes', 'students.*.health_profile.conditions.*.name' => 'required|string|max:160', 'students.*.health_profile.conditions.*.severity' => 'nullable|in:low,medium,high,unknown', 'students.*.health_profile.conditions.*.notes' => 'nullable|string|max:1000', 'students.*.health_profile.notes' => 'nullable|string|max:4000', 'students.*.health_profile.emergency_contact' => 'nullable|string|max:100',
            'students.*.insurance_profile' => 'nullable|array:basic,supplemental', 'students.*.insurance_profile.basic' => 'nullable|array:status,provider,plan,valid_from,valid_until', 'students.*.insurance_profile.basic.status' => 'nullable|in:insured,uninsured,unknown', 'students.*.insurance_profile.basic.provider' => 'nullable|string|max:200', 'students.*.insurance_profile.basic.plan' => 'nullable|string|max:200', 'students.*.insurance_profile.basic.valid_from' => 'nullable|date', 'students.*.insurance_profile.basic.valid_until' => 'nullable|date|after_or_equal:students.*.insurance_profile.basic.valid_from',
            'students.*.insurance_profile.supplemental' => 'nullable|array:status,insurer,plan,valid_from,valid_until', 'students.*.insurance_profile.supplemental.status' => 'nullable|in:insured,uninsured,unknown', 'students.*.insurance_profile.supplemental.insurer' => 'nullable|string|max:200', 'students.*.insurance_profile.supplemental.plan' => 'nullable|string|max:200', 'students.*.insurance_profile.supplemental.valid_from' => 'nullable|date', 'students.*.insurance_profile.supplemental.valid_until' => 'nullable|date|after_or_equal:students.*.insurance_profile.supplemental.valid_from',
            'students.*.support_profile' => 'nullable|array:agency,status,notes,plan', 'students.*.support_profile.notes' => 'nullable|string|max:4000', 'students.*.support_profile.plan' => 'nullable|string|max:200', 'students.*.support_profile.agency' => 'nullable|string|max:200', 'students.*.support_profile.status' => 'nullable|string|max:100',
            'documents' => 'nullable|array|max:10', 'documents.*.document_type' => 'required|in:identity,birth_certificate,guardianship,address,insurance,support,other', 'documents.*.student_index' => 'nullable|integer|min:0|max:7', 'documents.*.file' => 'required|file|mimes:pdf,jpg,jpeg,png|max:5120',
        ]);
        if (filter_var($data['parent']['is_deceased'] ?? false, FILTER_VALIDATE_BOOLEAN)) {
            throw ValidationException::withMessages(['parent.is_deceased' => 'ثبت درخواست باید توسط یکی از سرپرستان زنده انجام شود.']);
        }
        $this->requireStudentIdentifiers($data['students']);
        $challenge = OtpChallenge::whereKey($data['challenge_id'])->where('purpose', 'guardian_registration')->whereNotNull('verified_at')->where('expires_at', '>', now())->firstOrFail();
        $phone = $this->normalizePhone($data['parent']['phone']);
        abort_unless(hash_equals($challenge->phone, $phone), 422, 'شماره والد با شماره تأییدشده یکسان نیست.');
        $org = Organization::where('slug', $data['organization_slug'])->where('status', 'active')->firstOrFail();
        $this->validateStudentIdentifiers($org->id, $data['students']);
        $documents = $data['documents'] ?? [];
        $totalDocumentBytes = array_sum(array_map(fn ($document) => (int) $document['file']->getSize(), $documents));
        if ($totalDocumentBytes > 20 * 1024 * 1024) {
            throw ValidationException::withMessages(['documents' => 'مجموع حجم مدارک در هر درخواست نباید بیشتر از ۲۰ مگابایت باشد.']);
        }
        $storedPaths = [];
        try {
            $family = DB::transaction(function () use ($data, $documents, $hasher, $phone, $org, $challenge, $audit, &$storedPaths) {
                $lockedChallenge = OtpChallenge::whereKey($challenge->id)->where('purpose', 'guardian_registration')->whereNotNull('verified_at')->where('expires_at', '>', now())->lockForUpdate()->first();
                if (! $lockedChallenge) {
                    throw ValidationException::withMessages(['challenge_id' => 'کد تأیید منقضی یا قبلاً استفاده شده است.']);
                }
                if (! hash_equals($lockedChallenge->phone, $phone)) {
                    throw ValidationException::withMessages(['challenge_id' => 'شماره‌ی تأییدشده با اطلاعات والد مطابقت ندارد.']);
                }
                $hash = $hasher->hash($data['parent']['national_id']);
                $parent = User::where('national_id_hash', $hash)->lockForUpdate()->first();
                if ($parent && $parent->phone && $parent->phone !== $phone) {
                    throw ValidationException::withMessages(['parent.national_id' => 'این کد ملی قبلاً با شماره‌ی دیگری ثبت شده؛ درخواست باید توسط مدرسه بررسی شود.']);
                }
                if (! $parent) {
                    $parent = User::create(['id' => (string) Str::ulid(), 'name' => $data['parent']['name'], 'phone' => $phone, 'phone_verified_at' => $lockedChallenge->verified_at, 'national_id' => $hasher->normalize($data['parent']['national_id']), 'national_id_hash' => $hash, 'password' => Str::random(64), 'password_change_required' => true, 'status' => 'pending']);
                } elseif (! $parent->phone) {
                    $parent->forceFill(['phone' => $phone, 'phone_verified_at' => $lockedChallenge->verified_at])->save();
                }
                if (Family::where('organization_id', $org->id)->where('created_by', $parent->id)->where('registration_status', 'pending')->exists()) {
                    throw ValidationException::withMessages(['registration' => 'برای این والد یک درخواست در انتظار بررسی وجود دارد.']);
                }
                $family = Family::create(['id' => (string) Str::ulid(), 'organization_id' => $org->id, 'title' => 'خانواده '.$data['parent']['name'], 'created_by' => $parent->id, 'registration_status' => 'pending']);
                FamilyGuardian::create(['id' => (string) Str::ulid(), 'family_id' => $family->id, 'user_id' => $parent->id, 'name' => $data['parent']['name'], 'national_id' => $hasher->normalize($data['parent']['national_id']), 'national_id_hash' => $hash, 'phone' => $phone, 'relationship' => $data['parent']['relationship'], 'is_primary' => true, 'can_pay' => true, 'can_view_financials' => true, 'verification_status' => 'otp_verified', 'verified_at' => $lockedChallenge->verified_at]);
                $this->replaceSecondaryGuardians($family, $data, $hasher);
                $studentRecords = [];
                foreach ($data['students'] as $index => $studentData) {
                    $studentRecords[$index] = $this->createStudent($family, $org->id, $studentData, $hasher);
                }
                foreach ($documents as $documentData) {
                    $studentIndex = isset($documentData['student_index']) ? (int) $documentData['student_index'] : null;
                    if ($studentIndex !== null && ! isset($studentRecords[$studentIndex])) {
                        throw ValidationException::withMessages(['documents' => 'مدرک به ردیف دانش‌آموز معتبر متصل نیست.']);
                    }
                    $file = $documentData['file'];
                    $documentId = (string) Str::ulid();
                    $extension = strtolower($file->extension() ?: 'bin');
                    $path = "family-documents/{$org->id}/{$family->id}/{$documentId}.{$extension}";
                    $contents = $file->get();
                    if (! is_string($contents) || ! Storage::disk('private')->put($path, Crypt::encryptString($contents))) {
                        throw new \RuntimeException('Private family document storage failed.');
                    }$storedPaths[] = $path;
                    unset($contents);
                    $document = FamilyDocument::create(['id' => $documentId, 'organization_id' => $org->id, 'family_id' => $family->id, 'student_id' => $studentIndex !== null ? $studentRecords[$studentIndex]->id : null, 'uploaded_by' => $parent->id, 'document_type' => $documentData['document_type'], 'disk_path' => $path, 'original_name' => mb_substr(basename($file->getClientOriginalName()), 0, 255), 'mime_type' => $file->getMimeType() ?: 'application/octet-stream', 'size_bytes' => $file->getSize(), 'review_status' => 'pending']);
                    $audit->record('family.document_uploaded', $org->id, $document, ['document_type' => $document->document_type, 'source' => 'initial_registration']);
                }
                $lockedChallenge->delete();
                $audit->record('family.registration_submitted', $org->id, $family, ['student_count' => count($data['students']), 'document_count' => count($documents), 'declared_by_parent' => true]);

                return $family;
            }, 1);
        } catch (\Throwable $error) {
            foreach ($storedPaths as $path) {
                Storage::disk('private')->delete($path);
            }throw $error;
        }

        return response()->json(['family_id' => $family->id, 'status' => 'pending_school_review', 'message' => 'درخواست ثبت شد و پس از بررسی مدیر مدرسه نتیجه پیامک می‌شود.'], 201);
    }

    public function myRegistration(Request $request)
    {
        $org = $request->attributes->get('organization');
        $families = Family::where('organization_id', $org->id)->where('created_by', $request->user()->id)->with(['guardians', 'students' => fn ($q) => $q->where('organization_id', $org->id), 'documents' => fn ($q) => $q->where('organization_id', $org->id)->where(fn ($document) => $document->whereNull('student_id')->orWhereHas('student', fn ($student) => $student->where('organization_id', $org->id)->whereColumn('students.family_id', 'family_documents.family_id'))), 'documents.student' => fn ($q) => $q->where('organization_id', $org->id)->select(['id', 'organization_id', 'first_name', 'last_name']), 'appeals' => fn ($q) => $q->where('organization_id', $org->id)->whereHas('family', fn ($family) => $family->where('organization_id', $org->id)), 'changeRequests' => fn ($q) => $q->where('organization_id', $org->id)->whereHas('family', fn ($family) => $family->where('organization_id', $org->id))])->latest()->get();

        return response()->json(['data' => $families->map(fn ($family) => [
            'id' => $family->id, 'title' => $family->title, 'status' => $family->registration_status, 'rejection_reason' => $family->rejection_reason, 'reviewed_at' => $family->reviewed_at,
            'guardians' => $family->guardians->map(fn ($g) => ['id' => $g->id, 'name' => $g->name, 'national_id' => $g->national_id, 'phone' => $g->phone, 'relationship' => $g->relationship, 'is_primary' => $g->is_primary, 'is_deceased' => $g->is_deceased]),
            'students' => $family->students->map(fn ($s) => ['id' => $s->id, 'first_name' => $s->first_name, 'last_name' => $s->last_name, 'national_id' => $s->national_id, 'student_number' => $s->student_number, 'birth_date' => $s->birth_date?->format('Y-m-d'), 'gender' => $s->gender, 'grade' => $s->grade, 'health_profile' => $s->health_profile, 'insurance_profile' => $s->insurance_profile, 'support_profile' => $s->support_profile]),
            'documents' => $family->documents->map(fn ($d) => ['id' => $d->id, 'student_id' => $d->student_id, 'student_name' => $d->student ? trim($d->student->first_name.' '.$d->student->last_name) : null, 'document_type' => $d->document_type, 'original_name' => $d->original_name, 'mime_type' => $d->mime_type, 'size_bytes' => $d->size_bytes, 'review_status' => $d->review_status, 'review_note' => $d->review_note, 'created_at' => $d->created_at]),
            'appeals' => $family->appeals->map(fn ($a) => ['id' => $a->id, 'reason' => $a->reason, 'status' => $a->status, 'resolution_note' => $a->resolution_note, 'created_at' => $a->created_at]),
            'change_requests' => $family->changeRequests->map(fn ($r) => ['id' => $r->id, 'reason' => $r->reason, 'status' => $r->status, 'review_note' => $r->review_note, 'proposed_changes' => $r->proposed_changes, 'created_at' => $r->created_at]),
        ])])->header('Cache-Control', 'no-store, private');
    }

    public function resubmit(Request $request, string $familyId, IdentityHasher $hasher, AuditLogger $audit)
    {
        $org = $request->attributes->get('organization');
        $data = $request->validate([
            'parent.name' => 'required|string|max:200', 'parent.relationship' => 'required|in:father,mother,guardian',
            'second_parent.name' => 'required|string|max:200', 'second_parent.national_id' => 'required|string|max:20', 'second_parent.phone' => 'nullable|required_unless:second_parent.is_deceased,true|string|max:30', 'second_parent.relationship' => 'required|in:father,mother,guardian', 'second_parent.is_deceased' => 'required|boolean',
            'guardian' => 'nullable|array', 'guardian.name' => 'nullable|required_if:second_parent.is_deceased,true|string|max:200', 'guardian.national_id' => 'nullable|required_if:second_parent.is_deceased,true|string|max:20', 'guardian.phone' => 'nullable|required_if:second_parent.is_deceased,true|string|max:30', 'guardian.relationship' => 'nullable|required_if:second_parent.is_deceased,true|string|max:80',
            'students' => 'required|array|min:1|max:8', 'students.*.id' => 'nullable|ulid|distinct', 'students.*.first_name' => 'required|string|max:100', 'students.*.last_name' => 'required|string|max:100', 'students.*.national_id' => 'nullable|string|max:20', 'students.*.student_number' => 'nullable|string|max:80', 'students.*.birth_date' => 'nullable|date', 'students.*.grade' => 'nullable|string|max:50', 'students.*.gender' => 'nullable|string|max:30',
            'students.*.health_profile' => 'nullable|array:conditions,notes,emergency_contact', 'students.*.health_profile.conditions' => 'nullable|array|max:30', 'students.*.health_profile.conditions.*' => 'required|array:name,severity,notes', 'students.*.health_profile.conditions.*.name' => 'required|string|max:160', 'students.*.health_profile.conditions.*.severity' => 'nullable|in:low,medium,high,unknown', 'students.*.health_profile.conditions.*.notes' => 'nullable|string|max:1000', 'students.*.health_profile.notes' => 'nullable|string|max:4000', 'students.*.health_profile.emergency_contact' => 'nullable|string|max:100', 'students.*.insurance_profile' => 'nullable|array:basic,supplemental', 'students.*.insurance_profile.basic' => 'nullable|array:status,provider,plan,valid_from,valid_until', 'students.*.insurance_profile.basic.status' => 'nullable|in:insured,uninsured,unknown', 'students.*.insurance_profile.basic.provider' => 'nullable|string|max:200', 'students.*.insurance_profile.basic.plan' => 'nullable|string|max:200', 'students.*.insurance_profile.basic.valid_from' => 'nullable|date', 'students.*.insurance_profile.basic.valid_until' => 'nullable|date|after_or_equal:students.*.insurance_profile.basic.valid_from', 'students.*.insurance_profile.supplemental' => 'nullable|array:status,insurer,plan,valid_from,valid_until', 'students.*.insurance_profile.supplemental.status' => 'nullable|in:insured,uninsured,unknown', 'students.*.insurance_profile.supplemental.insurer' => 'nullable|string|max:200', 'students.*.insurance_profile.supplemental.plan' => 'nullable|string|max:200', 'students.*.insurance_profile.supplemental.valid_from' => 'nullable|date', 'students.*.insurance_profile.supplemental.valid_until' => 'nullable|date|after_or_equal:students.*.insurance_profile.supplemental.valid_from', 'students.*.support_profile' => 'nullable|array:agency,status,notes,plan', 'students.*.support_profile.notes' => 'nullable|string|max:4000', 'students.*.support_profile.plan' => 'nullable|string|max:200', 'students.*.support_profile.agency' => 'nullable|string|max:200', 'students.*.support_profile.status' => 'nullable|string|max:100',
        ]);
        if (filter_var($data['second_parent']['is_deceased'] ?? false, FILTER_VALIDATE_BOOLEAN) && empty($data['guardian']['national_id'])) {
            throw ValidationException::withMessages(['guardian' => 'اگر والد دوم فوت‌شده است، اطلاعات قیم/سرپرست را کامل کنید.']);
        }
        $this->requireStudentIdentifiers($data['students']);
        $family = Family::where('organization_id', $org->id)->where('created_by', $request->user()->id)->whereKey($familyId)->where('registration_status', 'changes_requested')->with(['guardians', 'students' => fn ($q) => $q->where('organization_id', $org->id)])->firstOrFail();
        $this->validateStudentIdentifiers($org->id, $data['students'], $family->id);
        $existingIds = collect($data['students'])->pluck('id')->filter()->unique();
        abort_unless($existingIds->count() === Student::where('organization_id', $org->id)->where('family_id', $family->id)->whereIn('id', $existingIds)->count(), 422, 'شناسه‌ی یک دانش‌آموز به این پرونده تعلق ندارد.');
        $updated = DB::transaction(function () use ($family, $org, $data, $hasher, $existingIds, $request, $audit) {
            $locked = Family::where('organization_id', $org->id)->whereKey($family->id)->lockForUpdate()->firstOrFail();
            abort_unless($locked->registration_status === 'changes_requested', 409, 'این پرونده دیگر نیازمند اصلاح نیست.');
            $primary = $locked->guardians()->where('is_primary', true)->where('user_id', $request->user()->id)->firstOrFail();
            $primary->update(['name' => $data['parent']['name'], 'relationship' => $data['parent']['relationship']]);
            $request->user()->forceFill(['name' => $data['parent']['name']])->save();
            $locked->guardians()->where('is_primary', false)->delete();
            $this->replaceSecondaryGuardians($locked, $data, $hasher);
            $removed = $locked->students()->where('organization_id', $org->id)->whereNotIn('id', $existingIds)->get();
            foreach ($removed as $orphan) {
                $orphan->fill(['student_number' => null, 'national_id' => null, 'national_id_hash' => null, 'health_profile' => [], 'insurance_profile' => [], 'support_profile' => []])->save();
                $orphan->delete();
            }
            foreach ($data['students'] as $item) {
                $studentId = $item['id'] ?? null;
                unset($item['id']);
                $this->upsertStudent($locked, $org->id, $item, $hasher, $studentId);
            }
            $locked->update(['title' => 'خانواده '.$data['parent']['name'], 'registration_status' => 'pending', 'rejection_reason' => null, 'reviewed_at' => null, 'reviewed_by' => null]);
            $updated = $locked->load('students', 'guardians');
            $audit->record('family.registration_resubmitted', $org->id, $updated, ['student_count' => $updated->students->count()]);

            return $updated;
        }, 3);

        return response()->json(['family_id' => $updated->id, 'status' => 'pending_school_review', 'message' => 'اطلاعات اصلاح شد و دوباره برای بررسی مدرسه ارسال شد.']);
    }

    private function replaceSecondaryGuardians(Family $family, array $data, IdentityHasher $hasher): void
    {
        foreach (['second_parent', 'guardian'] as $key) {
            $person = $data[$key] ?? [];
            if (empty($person['name']) || empty($person['national_id'])) {
                continue;
            }$hash = $hasher->hash($person['national_id']);
            FamilyGuardian::create(['id' => (string) Str::ulid(), 'family_id' => $family->id, 'user_id' => null, 'name' => $person['name'], 'national_id' => $hasher->normalize($person['national_id']), 'national_id_hash' => $hash, 'phone' => ! empty($person['phone']) ? $this->normalizePhone($person['phone']) : null, 'relationship' => $person['relationship'] ?? 'guardian', 'is_deceased' => $person['is_deceased'] ?? ($key === 'second_parent' && ($data['second_parent']['is_deceased'] ?? false)), 'is_primary' => false, 'can_pay' => $key === 'second_parent', 'can_view_financials' => $key === 'second_parent', 'verification_status' => 'declared']);
        }
    }

    private function createStudent(Family $family, string $organizationId, array $item, IdentityHasher $hasher): Student
    {
        return $this->upsertStudent($family, $organizationId, $item, $hasher, null);
    }

    private function upsertStudent(Family $family, string $organizationId, array $item, IdentityHasher $hasher, ?string $studentId): Student
    {
        $nat = ! empty($item['national_id']) ? $hasher->normalize($item['national_id']) : null;
        $health = $item['health_profile'] ?? [];
        if ($health) {
            $health['source'] = 'parent_self_report';
        }$insurance = $item['insurance_profile'] ?? [];
        foreach (['basic', 'supplemental'] as $coverage) {
            if (isset($insurance[$coverage]) && is_array($insurance[$coverage])) {
                $insurance[$coverage]['source'] = 'parent_self_report';
            }
        }$support = $item['support_profile'] ?? [];
        if ($support) {
            $support['source'] = 'parent_self_report';
        }
        $student = $studentId ? Student::where('organization_id', $organizationId)->where('family_id', $family->id)->whereKey($studentId)->firstOrFail() : new Student(['id' => (string) Str::ulid(), 'organization_id' => $organizationId, 'family_id' => $family->id]);
        $student->fill(['student_number' => $item['student_number'] ?? null, 'national_id' => $nat, 'national_id_hash' => $nat ? $hasher->hash($nat) : null, 'first_name' => $item['first_name'], 'last_name' => $item['last_name'], 'birth_date' => $item['birth_date'] ?? null, 'gender' => $item['gender'] ?? null, 'grade' => $item['grade'] ?? null, 'health_profile' => $health, 'insurance_profile' => $insurance, 'support_profile' => $support, 'registration_status' => 'pending', 'approved_at' => null, 'approved_by' => null])->save();

        return $student;
    }

    private function requireStudentIdentifiers(array $students): void
    {
        foreach ($students as $item) {
            if (empty($item['national_id']) && empty($item['student_number'])) {
                throw ValidationException::withMessages(['students' => 'برای هر دانش‌آموز کد ملی یا شناسه دانش‌آموزی لازم است.']);
            }
        }
    }

    private function validateStudentIdentifiers(string $organizationId, array $students, ?string $excludeFamilyId = null): void
    {
        $seenNational = [];
        $seenNumbers = [];
        foreach ($students as $student) {
            if (! empty($student['national_id'])) {
                $hash = app(IdentityHasher::class)->hash($student['national_id']);
                if (in_array($hash, $seenNational, true)) {
                    throw ValidationException::withMessages(['students' => 'کد ملی تکراری در همین فرم وجود دارد.']);
                }$seenNational[] = $hash;
                $query = Student::where('organization_id', $organizationId)->where('national_id_hash', $hash);
                if ($excludeFamilyId) {
                    $query->where(function ($q) use ($excludeFamilyId) {
                        $q->whereNull('family_id')->orWhere('family_id', '!=', $excludeFamilyId);
                    });
                }if ($query->exists()) {
                    throw ValidationException::withMessages(['students' => 'پرونده‌ای با این کد ملی در مدرسه دیگری از این درخواست وجود دارد.']);
                }
            }if (! empty($student['student_number'])) {
                $number = (string) $student['student_number'];
                if (in_array($number, $seenNumbers, true)) {
                    throw ValidationException::withMessages(['students' => 'شناسه دانش‌آموزی تکراری در همین فرم وجود دارد.']);
                }$seenNumbers[] = $number;
                $query = Student::where('organization_id', $organizationId)->where('student_number', $number);
                if ($excludeFamilyId) {
                    $query->where(function ($q) use ($excludeFamilyId) {
                        $q->whereNull('family_id')->orWhere('family_id', '!=', $excludeFamilyId);
                    });
                }if ($query->exists()) {
                    throw ValidationException::withMessages(['students' => 'شناسه دانش‌آموزی در پرونده‌ی دیگری در این سازمان ثبت شده است.']);
                }
            }
        }
    }

    private function normalizePhone(string $phone): string
    {
        $digits = ['۰' => '0', '۱' => '1', '۲' => '2', '۳' => '3', '۴' => '4', '۵' => '5', '۶' => '6', '۷' => '7', '۸' => '8', '۹' => '9', '٠' => '0', '١' => '1', '٢' => '2', '٣' => '3', '٤' => '4', '٥' => '5', '٦' => '6', '٧' => '7', '٨' => '8', '٩' => '9'];
        $phone = preg_replace('/\D/', '', strtr($phone, $digits));
        if (str_starts_with($phone, '0098')) {
            $phone = '0'.substr($phone, 4);
        } elseif (str_starts_with($phone, '98')) {
            $phone = '0'.substr($phone, 2);
        }abort_unless(preg_match('/^09\d{9}$/', $phone), 422, 'شماره موبایل معتبر نیست.');

        return $phone;
    }
}
