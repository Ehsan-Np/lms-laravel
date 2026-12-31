<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Family;
use App\Models\FamilyGuardian;
use App\Models\OrganizationMembership;
use App\Models\Student;
use App\Models\User;
use App\Services\AuditLogger;
use App\Services\NotificationDispatcher;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class RegistrationApprovalController extends Controller
{
    public function index(Request $request)
    {
        $org = $request->attributes->get('organization');
        $membership = $request->attributes->get('membership');
        abort_unless($request->user()->is_platform_admin || in_array($membership?->role_key, ['organization_admin', 'school_manager'], true) || ($membership?->hasPermission('registrations.approve') ?? false), 403);

        return response()->json(Family::where('organization_id', $org->id)->where('registration_status', 'pending')->with(['guardians' => fn ($q) => $q->select(['id', 'family_id', 'user_id', 'name', 'relationship', 'is_primary', 'verification_status']), 'students' => fn ($q) => $q->where('organization_id', $org->id)->select(['id', 'organization_id', 'family_id', 'first_name', 'last_name', 'student_number', 'birth_date', 'grade', 'registration_status']), 'documents' => fn ($q) => $q->where('organization_id', $org->id), 'documents.student' => fn ($q) => $q->where('organization_id', $org->id)->select(['id', 'organization_id', 'first_name', 'last_name'])])->latest()->paginate(30))->header('Cache-Control', 'no-store, private');
    }

    public function approve(Request $request, string $familyId, AuditLogger $audit, NotificationDispatcher $notifications)
    {
        $org = $request->attributes->get('organization');
        $membership = $request->attributes->get('membership');
        abort_unless($request->user()->is_platform_admin || in_array($membership?->role_key, ['organization_admin', 'school_manager'], true) || ($membership?->hasPermission('registrations.approve') ?? false), 403);
        $family = DB::transaction(function () use ($familyId, $org, $request, $audit) {
            $family = Family::where('organization_id', $org->id)->whereKey($familyId)->lockForUpdate()->firstOrFail();
            abort_unless($family->registration_status === 'pending', 409, 'فقط درخواست در انتظار بررسی قابل تأیید است.');
            $guardians = FamilyGuardian::where('family_id', $family->id)->lockForUpdate()->get();
            $students = Student::where('organization_id', $org->id)->where('family_id', $family->id)->lockForUpdate()->get();
            $family->setRelation('guardians', $guardians);
            $family->setRelation('students', $students);
            $family->update(['registration_status' => 'approved', 'reviewed_at' => now(), 'reviewed_by' => $request->user()->id, 'rejection_reason' => null]);
            foreach ($family->guardians as $guardian) {
                if ($guardian->user && ! $guardian->is_deceased) {
                    $guardian->user->forceFill(['status' => 'active', 'approved_at' => now(), 'approved_by' => $request->user()->id])->save();
                    $guardian->update(['verification_status' => $guardian->phone ? 'otp_verified' : 'approved']);
                    $guardianMembership = OrganizationMembership::firstOrNew(['organization_id' => $org->id, 'user_id' => $guardian->user_id, 'role_key' => 'guardian']);
                    if (! $guardianMembership->exists) {
                        $guardianMembership->id = (string) Str::ulid();
                    }
                    $guardianMembership->fill(['status' => 'active', 'permissions' => []])->save();
                }
            }
            foreach ($family->students as $candidate) {
                $student = Student::where('organization_id', $org->id)->where('family_id', $family->id)->whereKey($candidate->id)->lockForUpdate()->firstOrFail();
                $primaryGuardian = $family->guardians->first(fn ($g) => $g->is_primary && ! $g->is_deceased && $g->verification_status === 'otp_verified');
                if (! $student->user_id) {
                    $name = trim($student->first_name.' '.$student->last_name);
                    $studentUser = $student->national_id_hash ? User::where('national_id_hash', $student->national_id_hash)->lockForUpdate()->first() : null;
                    if (! $studentUser) {
                        $studentUser = User::create(['id' => (string) Str::ulid(), 'name' => $name, 'phone' => $primaryGuardian?->phone, 'phone_verified_at' => $primaryGuardian?->verified_at, 'national_id' => $student->national_id, 'national_id_hash' => $student->national_id_hash, 'password' => Str::random(64), 'password_change_required' => true, 'status' => 'active', 'approved_at' => now(), 'approved_by' => $request->user()->id]);
                    }
                } else {
                    $studentUser = User::whereKey($student->user_id)->lockForUpdate()->firstOrFail();
                }
                abort_if($studentUser->is_platform_admin, 409, 'حساب مدیر سامانه نمی‌تواند به حساب دانش‌آموز تبدیل شود.');
                $updates = ['status' => 'active', 'approved_at' => now(), 'approved_by' => $request->user()->id];
                if (! $studentUser->phone && $primaryGuardian?->phone) {
                    $updates['phone'] = $primaryGuardian->phone;
                    $updates['phone_verified_at'] = $primaryGuardian->verified_at;
                }$studentUser->forceFill($updates)->save();
                $student->update(['user_id' => $studentUser->id, 'registration_status' => 'active', 'approved_at' => now(), 'approved_by' => $request->user()->id]);
                $studentMembership = OrganizationMembership::firstOrNew(['organization_id' => $org->id, 'user_id' => $studentUser->id, 'role_key' => 'student']);
                if (! $studentMembership->exists) {
                    $studentMembership->id = (string) Str::ulid();
                }$studentMembership->fill(['status' => 'active', 'permissions' => []])->save();
            }
            $family->load(['guardians.user', 'students' => fn ($students) => $students->where('organization_id', $org->id)->with('account')]);
            $audit->record('family.registration_approved', $org->id, $family, ['approved_by' => $request->user()->id]);

            return $family->load(['guardians.user', 'students' => fn ($students) => $students->where('organization_id', $org->id)->with('account')]);
        }, 3);
        foreach ($family->guardians as $guardian) {
            if ($guardian->user && ! $guardian->is_deceased) {
                try {
                    $notifications->notify($guardian->user, $org, 'registration.approved', 'ثبت‌نام تأیید شد', 'حساب شما فعال شد. برای دریافت اعلان‌ها، ربات مدرسه را از پنل متصل کنید.', ['family_id' => $family->id], 'guardian');
                } catch (\Throwable $e) {
                    logger()->error('Registration approval notification could not be queued', ['family_id' => $family->id, 'guardian_id' => $guardian->id, 'exception' => get_class($e)]);
                }
            }
        }

        return response()->json(['status' => 'approved', 'family_id' => $family->id, 'students' => $family->students->map(fn ($s) => ['id' => $s->id, 'student_number' => $s->student_number, 'account_active' => (bool) $s->user_id])]);
    }

    public function reject(Request $request, string $familyId, AuditLogger $audit, NotificationDispatcher $notifications)
    {
        $org = $request->attributes->get('organization');
        $membership = $request->attributes->get('membership');
        abort_unless($request->user()->is_platform_admin || in_array($membership?->role_key, ['organization_admin', 'school_manager'], true) || ($membership?->hasPermission('registrations.approve') ?? false), 403);
        $data = $request->validate(['reason' => 'required|string|min:5|max:1000']);
        $family = DB::transaction(function () use ($familyId, $org, $request, $data, $audit) {
            $family = Family::where('organization_id', $org->id)->whereKey($familyId)->lockForUpdate()->firstOrFail();
            abort_unless($family->registration_status === 'pending', 409, 'فقط درخواست در انتظار بررسی قابل رد است.');
            $family->update(['registration_status' => 'changes_requested', 'rejection_reason' => $data['reason'], 'reviewed_at' => now(), 'reviewed_by' => $request->user()->id]);
            foreach (Student::where('organization_id', $org->id)->where('family_id', $family->id)->get() as $student) {
                $student->update(['registration_status' => 'pending']);
            }
            $primary = $family->guardians()->where('is_primary', true)->whereNotNull('user_id')->first();
            if ($primary?->user) {
                $primary->user->forceFill(['status' => 'active'])->save();
                $guardianMembership = OrganizationMembership::firstOrNew(['organization_id' => $org->id, 'user_id' => $primary->user_id, 'role_key' => 'guardian']);
                if (! $guardianMembership->exists) {
                    $guardianMembership->id = (string) Str::ulid();
                }$guardianMembership->fill(['status' => 'active', 'permissions' => []])->save();
            }
            $family->load('guardians.user');
            $audit->record('family.registration_rejected', $org->id, $family, ['reason' => $data['reason']]);

            return $family;
        }, 3);
        foreach ($family->guardians as $guardian) {
            if ($guardian->user && $guardian->is_primary && ! $guardian->is_deceased) {
                try {
                    $notifications->notify($guardian->user, $org, 'registration.changes_requested', 'درخواست ثبت‌نام نیازمند اصلاح', 'درخواست خانوادگی برای اصلاح برگشت داده شد. با ورود به حساب و مراجعه به پرونده خانواده، اطلاعات را اصلاح و دوباره ارسال کنید.', ['family_id' => $family->id], 'guardian');
                } catch (\Throwable $e) {
                    logger()->error('Registration rejection notification failed', ['family_id' => $family->id, 'exception' => get_class($e)]);
                }
            }
        }

        return response()->json(['status' => 'changes_requested', 'family_id' => $family->id, 'reason' => $family->rejection_reason, 'resubmit_endpoint' => '/api/family/registration/'.$family->id]);
    }
}
