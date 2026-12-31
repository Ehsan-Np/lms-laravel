<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\AttendanceRepeatedAbsenceEvent;
use App\Models\AttendanceRepeatedAbsenceFollowup;
use App\Models\AttendanceRepeatedAbsenceFollowupAction;
use App\Models\AttendanceRepeatedAbsencePolicy;
use App\Models\OrganizationMembership;
use App\Models\Student;
use App\Services\AuditLogger;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class AttendanceFollowupController extends Controller
{
    private const STATUSES = ['open', 'acknowledged', 'contacted', 'resolved', 'referred'];

    private const CONTACT_METHODS = ['phone', 'in_person', 'portal', 'other'];

    public function index(Request $request)
    {
        $this->authorizeManage($request);
        $filters = $request->validate([
            'status' => 'sometimes|in:all,open,acknowledged,contacted,resolved,referred',
            'student_id' => 'sometimes|ulid',
            'per_page' => 'sometimes|integer|min:1|max:100',
            'page' => 'sometimes|integer|min:1',
        ]);
        $organization = $request->attributes->get('organization');
        $query = AttendanceRepeatedAbsenceFollowup::query()
            ->where('organization_id', $organization->id)
            ->with([
                'student:id,organization_id,first_name,last_name,student_number',
                'creator:id,name',
                'assignedMembership:id,organization_id,user_id,role_key,status',
                'assignedMembership.user:id,name,email',
                'actions' => fn ($actions) => $actions->with('actor:id,name')->orderByDesc('created_at')->limit(50),
            ])
            ->when(($filters['status'] ?? 'open') !== 'all', fn ($query) => $query->where('status', $filters['status'] ?? 'open'))
            ->when(isset($filters['student_id']), fn ($query) => $query->where('student_id', $filters['student_id']))
            ->orderByRaw("CASE status WHEN 'open' THEN 0 WHEN 'acknowledged' THEN 1 WHEN 'contacted' THEN 2 ELSE 3 END")
            ->orderByDesc('updated_at');

        $members = OrganizationMembership::query()->where('organization_id', $organization->id)->activeAt()->with('user:id,name,email')->get()
            ->filter(fn (OrganizationMembership $membership) => $membership->user?->status === 'active'
                && (in_array($membership->role_key, ['organization_admin', 'school_manager'], true) || $membership->hasPermission('attendance.manage')))
            ->map(fn (OrganizationMembership $membership) => [
                'id' => $membership->id,
                'user_id' => $membership->user_id,
                'name' => $membership->user?->name,
                'email' => $membership->user?->email,
                'role_key' => $membership->role_key,
            ])->values();

        return response()->json([
            'data' => $query->paginate(min(100, (int) ($filters['per_page'] ?? 25))),
            'assignable_members' => $members,
        ])->header('Cache-Control', 'no-store, private');
    }

    public function store(Request $request, AuditLogger $audit)
    {
        $this->authorizeManage($request);
        $data = $request->validate([
            'student_id' => 'required|ulid',
            'source_event_id' => 'nullable|ulid',
            'assigned_to_membership_id' => 'nullable|ulid',
            'context_note' => 'nullable|string|max:2000',
        ]);
        $organization = $request->attributes->get('organization');
        $policy = AttendanceRepeatedAbsencePolicy::where('organization_id', $organization->id)->where('enabled', true)->firstOrFail();
        $student = Student::where('organization_id', $organization->id)->where('registration_status', 'active')->whereKey($data['student_id'])->firstOrFail();
        $assignedId = $this->validatedAssignee($organization->id, $data['assigned_to_membership_id'] ?? null);
        $sourceEventId = null;
        if (! empty($data['source_event_id'])) {
            $sourceEventId = AttendanceRepeatedAbsenceEvent::where('organization_id', $organization->id)
                ->where('policy_id', $policy->id)->where('student_id', $student->id)
                ->where('status', 'threshold_met')->whereKey($data['source_event_id'])->value('id');
            abort_unless($sourceEventId, 404);
        }

        $case = DB::transaction(function () use ($organization, $policy, $student, $request, $assignedId, $sourceEventId, $data, $audit) {
            Student::where('organization_id', $organization->id)->where('registration_status', 'active')->whereKey($student->id)->lockForUpdate()->firstOrFail();
            $alreadyOpen = AttendanceRepeatedAbsenceFollowup::where('organization_id', $organization->id)
                ->where('student_id', $student->id)->whereIn('status', ['open', 'acknowledged', 'contacted'])->exists();
            if ($alreadyOpen) {
                throw ValidationException::withMessages(['student_id' => 'برای این دانش‌آموز پروندهٔ پیگیری بازی وجود دارد؛ همان پرونده را ادامه دهید.']);
            }
            $case = AttendanceRepeatedAbsenceFollowup::create([
                'id' => (string) Str::ulid(),
                'organization_id' => $organization->id,
                'policy_id' => $policy->id,
                'student_id' => $student->id,
                'source_event_id' => $sourceEventId,
                'created_by' => $request->user()->id,
                'assigned_to_membership_id' => $assignedId,
                'status' => 'open',
                'context_note' => $data['context_note'] ?? null,
            ]);
            $this->appendAction($case, $request->user()->id, 'created', null, 'open', $assignedId, null, $data['context_note'] ?? null);
            $audit->record('attendance.repeated_absence_followup.created', $organization->id, $case, [
                'student_id' => $student->id, 'policy_id' => $policy->id,
                'source_event_id' => $sourceEventId, 'assigned_to_membership_id' => $assignedId,
            ]);

            return $case;
        }, 3);

        return response()->json(['followup' => $this->loadCase($case->id, $organization->id)], 201)->header('Cache-Control', 'no-store, private');
    }

    public function update(Request $request, string $followupId, AuditLogger $audit)
    {
        $this->authorizeManage($request);
        $data = $request->validate([
            'action' => 'required|in:acknowledge,contact,resolve,refer,reopen,assign,note',
            'assigned_to_membership_id' => 'sometimes|nullable|ulid',
            'contact_method' => 'required_if:action,contact|nullable|in:phone,in_person,portal,other',
            'contact_result' => 'required_if:action,contact,resolve,refer|nullable|string|max:2000',
            'context_note' => 'required_if:action,note|nullable|string|max:2000',
        ]);
        $organization = $request->attributes->get('organization');
        $assignedId = array_key_exists('assigned_to_membership_id', $data)
            ? $this->validatedAssignee($organization->id, $data['assigned_to_membership_id'])
            : null;

        $case = DB::transaction(function () use ($organization, $request, $data, $followupId, $assignedId, $audit) {
            $case = AttendanceRepeatedAbsenceFollowup::where('organization_id', $organization->id)->whereKey($followupId)->lockForUpdate()->firstOrFail();
            $from = $case->status;
            $action = $data['action'];
            if (in_array($from, ['resolved', 'referred'], true) && $action !== 'reopen') {
                throw ValidationException::withMessages(['action' => 'پروندهٔ مختومه/ارجاع‌شده فقط با بازگشایی قابل تغییر است.']);
            }
            $to = $from;
            if ($action === 'acknowledge') {
                if (! in_array($from, ['open', 'acknowledged'], true)) {
                    throw ValidationException::withMessages(['action' => 'پروندهٔ بسته‌شده قابل تأیید مجدد نیست.']);
                }
                $to = 'acknowledged';
                $case->acknowledged_by = $request->user()->id;
                $case->acknowledged_at = now();
            } elseif ($action === 'contact') {
                if (! in_array($from, ['open', 'acknowledged', 'contacted'], true)) {
                    throw ValidationException::withMessages(['action' => 'برای پروندهٔ بسته‌شده تماس جدید ثبت نمی‌شود؛ ابتدا آن را بازگشایی کنید.']);
                }
                $to = 'contacted';
                $case->contact_method = $data['contact_method'];
                $case->contact_result = $data['contact_result'];
                $case->last_contacted_at = now();
            } elseif (in_array($action, ['resolve', 'refer'], true)) {
                if (! in_array($from, ['open', 'acknowledged', 'contacted'], true)) {
                    throw ValidationException::withMessages(['action' => 'پرونده قبلاً بسته شده است.']);
                }
                $to = $action === 'resolve' ? 'resolved' : 'referred';
                $case->contact_result = $data['contact_result'];
                $case->closed_at = now();
            } elseif ($action === 'reopen') {
                if (! in_array($from, ['resolved', 'referred'], true)) {
                    throw ValidationException::withMessages(['action' => 'فقط پروندهٔ مختومه یا ارجاع‌شده بازگشایی می‌شود.']);
                }
                $to = 'open';
                $case->closed_at = null;
                $case->acknowledged_at = null;
                $case->acknowledged_by = null;
            } elseif ($action === 'assign') {
                if (in_array($from, ['resolved', 'referred'], true)) {
                    throw ValidationException::withMessages(['action' => 'ابتدا پرونده را بازگشایی کنید.']);
                }
                $case->assigned_to_membership_id = $assignedId;
            } elseif ($action === 'note') {
                $case->context_note = $data['context_note'];
            }

            if (array_key_exists('assigned_to_membership_id', $data) && $action !== 'assign') {
                if (in_array($from, ['resolved', 'referred'], true)) {
                    throw ValidationException::withMessages(['assigned_to_membership_id' => 'برای تغییر مسئول، ابتدا پرونده را بازگشایی کنید.']);
                }
                $case->assigned_to_membership_id = $assignedId;
            }
            $case->status = $to;
            $case->save();

            $detail = match ($action) {
                'contact', 'resolve', 'refer' => $data['contact_result'] ?? null,
                'note' => $data['context_note'] ?? null,
                default => null,
            };
            $this->appendAction($case, $request->user()->id, $action, $from, $to, $case->assigned_to_membership_id, $data['contact_method'] ?? $case->contact_method, $detail);
            $audit->record('attendance.repeated_absence_followup.'.$action, $organization->id, $case, [
                'student_id' => $case->student_id, 'from_status' => $from, 'to_status' => $to,
                'assigned_to_membership_id' => $case->assigned_to_membership_id,
                'contact_method' => $data['contact_method'] ?? null,
            ]);

            return $case;
        }, 3);

        return response()->json(['followup' => $this->loadCase($case->id, $organization->id)])->header('Cache-Control', 'no-store, private');
    }

    public function eraseSensitiveFollowup(Request $request, string $followupId, AuditLogger $audit)
    {
        $organization = $request->attributes->get('organization');
        $membership = $request->attributes->get('membership');
        abort_unless($request->user()->is_platform_admin || in_array($membership?->role_key, ['organization_admin', 'school_manager'], true), 403, 'حذف دائمی پرونده فقط برای مدیر مدرسه/سازمان مجاز است.');
        abort_unless(config('privacy.manual_case_erasure_enabled'), 409, 'حذف پرونده تا تأیید رسمی مدرسه دربارهٔ نگهداری یا حذف سوابق وابسته غیرفعال است.');
        $data = $request->validate([
            'reason' => 'required|string|min:8|max:500',
            'confirmation' => 'required|in:DELETE',
        ]);

        $actionsDeleted = DB::transaction(function () use ($organization, $followupId, $data, $audit) {
            DB::table('organizations')->where('id', $organization->id)->lockForUpdate()->first();
            $case = AttendanceRepeatedAbsenceFollowup::where('organization_id', $organization->id)->whereKey($followupId)->lockForUpdate()->firstOrFail();
            abort_if(DB::table('sensitive_retention_holds')->where('organization_id', $organization->id)->where('category', 'contact_followup')->where('record_id', $case->id)->whereNull('released_at')->exists(), 409, 'پرونده دارای legal hold فعال است و حذف نمی‌شود.');
            $actionCount = $case->actions()->count();
            $audit->record('attendance.repeated_absence_followup.manually_erased', $organization->id, $case, [
                'reason' => trim($data['reason']),
                'dependent_actions_removed' => $actionCount,
            ]);
            $case->delete();

            return $actionCount;
        }, 3);

        return response()->json(['status' => 'sensitive_followup_erased', 'dependent_actions_removed' => $actionsDeleted])->header('Cache-Control', 'no-store, private');
    }

    private function appendAction(AttendanceRepeatedAbsenceFollowup $case, string $actorId, string $action, ?string $from, ?string $to, ?string $assignedId, ?string $method, ?string $detail): void
    {
        AttendanceRepeatedAbsenceFollowupAction::create([
            'id' => (string) Str::ulid(), 'organization_id' => $case->organization_id,
            'followup_id' => $case->id, 'actor_user_id' => $actorId,
            'assigned_to_membership_id' => $assignedId, 'action_key' => $action,
            'from_status' => $from, 'to_status' => $to, 'contact_method' => $method,
            'encrypted_detail' => $detail, 'created_at' => now(),
        ]);
    }

    private function loadCase(string $id, string $organizationId): AttendanceRepeatedAbsenceFollowup
    {
        return AttendanceRepeatedAbsenceFollowup::where('organization_id', $organizationId)->whereKey($id)
            ->with(['student:id,organization_id,first_name,last_name,student_number', 'creator:id,name', 'assignedMembership.user:id,name,email', 'actions' => fn ($actions) => $actions->with('actor:id,name')->orderByDesc('created_at')->limit(100)])
            ->firstOrFail();
    }

    private function validatedAssignee(string $organizationId, ?string $membershipId): ?string
    {
        if (! $membershipId) {
            return null;
        }
        $membership = OrganizationMembership::where('organization_id', $organizationId)->whereKey($membershipId)->activeAt()->with('user')->firstOrFail();
        abort_unless($membership->user?->status === 'active'
            && (in_array($membership->role_key, ['organization_admin', 'school_manager'], true) || $membership->hasPermission('attendance.manage')), 422, 'مسئول باید عضویت فعال و مجوز مدیریت حضور و غیاب در همین مدرسه داشته باشد.');

        return $membership->id;
    }

    private function authorizeManage(Request $request): void
    {
        $membership = $request->attributes->get('membership');
        abort_unless($request->user()->is_platform_admin
            || in_array($membership?->role_key, ['organization_admin', 'school_manager'], true)
            || ($membership?->hasPermission('attendance.manage') ?? false), 403, 'دسترسی به پرونده‌های پیگیری غیبت مکرر مجاز نیست.');
    }
}
