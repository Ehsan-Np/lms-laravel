<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Family;
use App\Models\Student;
use App\Services\AuditLogger;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class StudentDossierController extends Controller
{
    public function reviewSensitiveProfile(Request $request, string $studentId, AuditLogger $audit)
    {
        $org = $request->attributes->get('organization');
        $membership = $request->attributes->get('membership');
        abort_unless($request->user()->is_platform_admin || in_array($membership?->role_key, ['organization_admin', 'school_manager'], true) || ($membership?->hasPermission('student.sensitive.review') ?? false), 403);
        $data = $request->validate([
            'health_profile' => 'sometimes|array:conditions,notes,emergency_contact',
            'health_profile.conditions' => 'sometimes|array|max:30',
            'health_profile.conditions.*' => 'required|array:name,severity,notes',
            'health_profile.conditions.*.name' => 'required|string|max:160',
            'health_profile.conditions.*.severity' => 'nullable|in:low,medium,high,unknown',
            'health_profile.conditions.*.notes' => 'nullable|string|max:1000',
            'health_profile.notes' => 'nullable|string|max:4000',
            'health_profile.emergency_contact' => 'nullable|string|max:100',
            'insurance_profile' => 'sometimes|array:basic,supplemental',
            'insurance_profile.basic' => 'sometimes|array:status,provider,plan,valid_from,valid_until',
            'insurance_profile.basic.status' => 'nullable|in:insured,uninsured,unknown',
            'insurance_profile.basic.provider' => 'nullable|string|max:200', 'insurance_profile.basic.plan' => 'nullable|string|max:200',
            'insurance_profile.basic.valid_from' => 'nullable|date', 'insurance_profile.basic.valid_until' => 'nullable|date|after_or_equal:insurance_profile.basic.valid_from',
            'insurance_profile.supplemental' => 'sometimes|array:status,insurer,plan,valid_from,valid_until',
            'insurance_profile.supplemental.status' => 'nullable|in:insured,uninsured,unknown',
            'insurance_profile.supplemental.insurer' => 'nullable|string|max:200', 'insurance_profile.supplemental.plan' => 'nullable|string|max:200',
            'insurance_profile.supplemental.valid_from' => 'nullable|date', 'insurance_profile.supplemental.valid_until' => 'nullable|date|after_or_equal:insurance_profile.supplemental.valid_from',
            'support_profile' => 'sometimes|array:agency,status,notes,plan',
            'support_profile.agency' => 'nullable|string|max:200', 'support_profile.status' => 'nullable|string|max:100',
            'support_profile.plan' => 'nullable|string|max:200', 'support_profile.notes' => 'nullable|string|max:4000',
        ]);
        $student = DB::transaction(function () use ($org, $studentId, $data, $request, $audit) {
            $student = Student::where('organization_id', $org->id)->whereKey($studentId)->lockForUpdate()->firstOrFail();
            foreach (['health_profile', 'support_profile'] as $field) {
                if (array_key_exists($field, $data)) {
                    $data[$field] = array_replace($student->{$field} ?? [], $data[$field] ?? []);
                }
            }
            if (array_key_exists('health_profile', $data)) {
                if (array_key_exists('conditions', $data['health_profile'])) {
                    $data['health_profile']['conditions'] = $request->input('health_profile.conditions', []);
                }
                $data['health_profile'] = array_replace($data['health_profile'], ['source' => 'school_review', 'reviewed_at' => now()->toIso8601String(), 'reviewed_by' => $request->user()->id]);
            }
            if (array_key_exists('insurance_profile', $data)) {
                $current = $student->insurance_profile ?? [];
                $incoming = $data['insurance_profile'] ?? [];
                $merged = array_replace($current, $incoming);
                foreach (['basic', 'supplemental'] as $coverage) {
                    if (array_key_exists($coverage, $incoming)) {
                        $merged[$coverage] = array_replace($current[$coverage] ?? [], $incoming[$coverage] ?? [], ['source' => 'school_review', 'reviewed_at' => now()->toIso8601String(), 'reviewed_by' => $request->user()->id]);
                    }
                }
                $data['insurance_profile'] = $merged;
            }
            if (array_key_exists('support_profile', $data)) {
                $data['support_profile'] = array_replace($data['support_profile'], ['source' => 'school_review', 'reviewed_at' => now()->toIso8601String(), 'reviewed_by' => $request->user()->id]);
            }
            $student->fill($data)->save();
            $audit->record('student.sensitive_profile.reviewed', $org->id, $student, ['reviewer_id' => $request->user()->id, 'fields' => array_keys($data)]);

            return $student;
        }, 3);

        return response()->json(['status' => 'reviewed', 'student_id' => $student->id])->header('Cache-Control', 'no-store, private');
    }

    public function eraseSensitiveProfile(Request $request, string $studentId, AuditLogger $audit)
    {
        $org = $request->attributes->get('organization');
        $membership = $request->attributes->get('membership');
        abort_unless($request->user()->is_platform_admin || in_array($membership?->role_key, ['organization_admin', 'school_manager'], true), 403);
        $data = $request->validate([
            'reason' => 'required|string|min:8|max:500',
            'confirmation' => 'required|in:DELETE',
        ]);

        DB::transaction(function () use ($org, $studentId, $data, $audit) {
            DB::table('organizations')->where('id', $org->id)->lockForUpdate()->first();
            $student = Student::where('organization_id', $org->id)->whereKey($studentId)->lockForUpdate()->firstOrFail();
            abort_if(! $student->health_profile && ! $student->insurance_profile && ! $student->support_profile, 409, 'اطلاعات حساس قابل حذف در این پرونده وجود ندارد.');
            $student->forceFill(['health_profile' => null, 'insurance_profile' => null, 'support_profile' => null])->save();
            $audit->record('student.sensitive_profile.erased', $org->id, $student, [
                'reason' => trim($data['reason']),
                'cleared_sections' => ['health', 'insurance', 'support'],
            ]);
        }, 3);

        return response()->json(['status' => 'sensitive_profile_erased'])->header('Cache-Control', 'no-store, private');
    }

    public function sensitiveProfile(Request $request, string $studentId, AuditLogger $audit)
    {
        $org = $request->attributes->get('organization');
        $membership = $request->attributes->get('membership');
        abort_unless($request->user()->is_platform_admin || in_array($membership?->role_key, ['organization_admin', 'school_manager'], true) || ($membership?->hasPermission('student.sensitive.read') ?? false) || ($membership?->hasPermission('student.sensitive.review') ?? false), 403);
        $student = Student::where('organization_id', $org->id)->whereKey($studentId)->firstOrFail();
        $family = $student->family_id ? Family::where('organization_id', $org->id)->whereKey($student->family_id)->first() : null;
        $guardianFlags = $family?->guardians()->get(['id', 'name', 'relationship', 'is_deceased'])->map(fn ($g) => ['id' => $g->id, 'name' => $g->name, 'relationship' => $g->relationship, 'is_deceased' => (bool) $g->is_deceased]);
        $audit->record('student.sensitive_profile.viewed', $org->id, $student, ['actor_role' => $membership?->role_key ?? 'platform_admin']);

        return response()->json(['student_id' => $student->id, 'health_profile' => $student->health_profile, 'insurance_profile' => $student->insurance_profile, 'support_profile' => $student->support_profile, 'guardian_flags' => $guardianFlags])->header('Cache-Control', 'no-store, private');
    }
}
