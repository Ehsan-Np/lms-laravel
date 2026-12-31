<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\AuditLogger;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class SensitiveRetentionController extends Controller
{
    private const CATEGORIES = ['contact_followup', 'disciplinary'];

    public function index(Request $request)
    {
        $this->authorizeManager($request);
        $org = $request->attributes->get('organization');
        $policies = DB::table('sensitive_retention_policies')->where('organization_id', $org->id)->orderByDesc('created_at')->get();
        $holds = DB::table('sensitive_retention_holds')->where('organization_id', $org->id)->orderByDesc('placed_at')->paginate(50);
        $holds->getCollection()->transform(function ($hold) {
            $hold->reason = $this->decryptHoldText($hold->reason, 'علت hold قابل رمزگشایی نیست؛ مدیر سامانه را مطلع کنید.');
            $hold->release_reason = $this->decryptHoldText($hold->release_reason, 'علت آزادسازی قابل رمزگشایی نیست.');

            return $hold;
        });
        $activeHolds = DB::table('sensitive_retention_holds')->where('organization_id', $org->id)->whereNull('released_at')->count();

        return response()->json(['policies' => $policies, 'holds' => $holds, 'active_holds' => $activeHolds, 'purge_enabled' => false])
            ->header('Cache-Control', 'no-store, private');
    }

    public function propose(Request $request, AuditLogger $audit)
    {
        $this->authorizeManager($request);
        $data = $request->validate(['category' => 'required|in:contact_followup,disciplinary', 'retention_days' => 'required|integer|min:1|max:36500', 'retention_anchor' => 'required|in:created_at,incident_date,closed_at,last_contacted_at', 'decision_note' => 'required|string|min:8|max:2000']);
        $allowedAnchors = $data['category'] === 'disciplinary' ? ['created_at', 'incident_date'] : ['created_at', 'closed_at', 'last_contacted_at'];
        abort_unless(in_array($data['retention_anchor'], $allowedAnchors, true), 422, 'مبنای زمانی انتخاب‌شده برای این دسته معتبر نیست.');
        $org = $request->attributes->get('organization');
        $policy = DB::transaction(function () use ($org, $request, $data, $audit) {
            DB::table('organizations')->where('id', $org->id)->lockForUpdate()->first();
            $id = (string) Str::ulid();
            $supersededIds = DB::table('sensitive_retention_policies')->where('organization_id', $org->id)->where('category', $data['category'])->where('status', 'pending')->pluck('id')->all();
            if ($supersededIds) {
                DB::table('sensitive_retention_policies')->whereIn('id', $supersededIds)->update(['status' => 'superseded', 'decision_note' => 'جایگزین پیشنهاد جدیدتر همان دسته شد.', 'decided_at' => now(), 'updated_at' => now()]);
                $audit->record('privacy.sensitive_retention.proposals_superseded', $org->id, null, ['policy_ids' => $supersededIds, 'replacement_policy_id' => $id, 'category' => $data['category']]);
            }
            DB::table('sensitive_retention_policies')->insert([
                'id' => $id, 'organization_id' => $org->id, 'category' => $data['category'],
                'retention_days' => $data['retention_days'], 'retention_anchor' => $data['retention_anchor'], 'status' => 'pending',
                'proposed_by' => $request->user()->id, 'decided_by' => null, 'decided_at' => null,
                'proposal_note' => trim($data['decision_note']), 'decision_note' => null, 'created_at' => now(), 'updated_at' => now(),
            ]);
            $audit->record('privacy.sensitive_retention.proposed', $org->id, null, ['policy_id' => $id, 'category' => $data['category'], 'retention_days' => $data['retention_days'], 'retention_anchor' => $data['retention_anchor']]);

            return DB::table('sensitive_retention_policies')->where('id', $id)->first();
        }, 3);

        return response()->json(['policy' => $policy, 'purge_enabled' => false], 201)->header('Cache-Control', 'no-store, private');
    }

    public function decide(Request $request, string $policyId, AuditLogger $audit)
    {
        $this->authorizeManager($request);
        $data = $request->validate(['decision' => 'required|in:approve,reject', 'decision_note' => 'required|string|min:8|max:2000']);
        $org = $request->attributes->get('organization');
        $policy = DB::transaction(function () use ($org, $request, $policyId, $data, $audit) {
            $row = DB::table('sensitive_retention_policies')->where('organization_id', $org->id)->where('id', $policyId)->lockForUpdate()->first();
            abort_unless($row && $row->status === 'pending', 404, 'درخواست در انتظار تصمیم پیدا نشد.');
            abort_unless($row->proposed_by !== $request->user()->id, 403, 'تصمیم‌گیرنده باید با پیشنهاددهنده متفاوت باشد.');
            DB::table('sensitive_retention_policies')->where('id', $policyId)->update([
                'status' => $data['decision'] === 'approve' ? 'approved' : 'rejected',
                'decided_by' => $request->user()->id, 'decided_at' => now(),
                'decision_note' => trim($data['decision_note']), 'updated_at' => now(),
            ]);
            $audit->record('privacy.sensitive_retention.decided', $org->id, null, ['policy_id' => $policyId, 'category' => $row->category, 'decision' => $data['decision'], 'retention_days' => (int) $row->retention_days, 'retention_anchor' => $row->retention_anchor, 'proposed_by' => $row->proposed_by, 'decided_by' => $request->user()->id]);

            return DB::table('sensitive_retention_policies')->where('id', $policyId)->first();
        }, 3);

        return response()->json(['policy' => $policy, 'purge_enabled' => false, 'message' => 'این تأیید صرفاً سیاست دوره را ثبت می‌کند؛ حذف دائمی خودکار/اجرایی فعال نیست.'])->header('Cache-Control', 'no-store, private');
    }

    public function dryRun(Request $request, AuditLogger $audit)
    {
        $this->authorizeManager($request);
        $org = $request->attributes->get('organization');
        $rows = [];
        foreach (self::CATEGORIES as $category) {
            $policy = DB::table('sensitive_retention_policies')->where('organization_id', $org->id)->where('category', $category)->where('status', 'approved')->orderByDesc('decided_at')->first();
            $count = 0;
            $cutoffDate = null;
            if ($policy) {
                $cutoff = now()->subDays((int) $policy->retention_days);
                $cutoffDate = $cutoff->toDateString();
                $table = $category === 'disciplinary' ? 'disciplinary_records' : 'attendance_repeated_absence_followups';
                $anchor = $policy->retention_anchor;
                $query = DB::table($table.' as r')->where('r.organization_id', $org->id)->whereNotNull('r.'.$anchor)->where('r.'.$anchor, '<=', $cutoff);
                $query->whereNotExists(fn ($q) => $q->selectRaw('1')->from('sensitive_retention_holds as h')->where('h.organization_id', $org->id)->where('h.category', $category)->whereColumn('h.record_id', 'r.id')->whereNull('h.released_at'));
                $count = $query->count();
            }
            $rows[] = ['category' => $category, 'approved_retention_days' => $policy ? (int) $policy->retention_days : null, 'retention_anchor' => $policy?->retention_anchor, 'cutoff_date' => $cutoffDate, 'eligible_count' => $count, 'legal_holds_excluded' => DB::table('sensitive_retention_holds')->where('organization_id', $org->id)->where('category', $category)->whereNull('released_at')->count(), 'action' => 'dry_run_only_no_deletion'];
        }
        $audit->record('privacy.sensitive_retention.dry_run', $org->id, null, ['categories' => array_column($rows, 'category'), 'eligible_counts' => array_column($rows, 'eligible_count')]);

        return response()->json(['data' => $rows, 'purge_enabled' => false])->header('Cache-Control', 'no-store, private');
    }

    public function placeHold(Request $request, AuditLogger $audit)
    {
        $this->authorizeManager($request);
        $data = $request->validate(['category' => 'required|in:contact_followup,disciplinary', 'record_id' => 'required|ulid', 'reason' => 'required|string|min:8|max:2000']);
        $org = $request->attributes->get('organization');
        $table = $data['category'] === 'disciplinary' ? 'disciplinary_records' : 'attendance_repeated_absence_followups';
        $id = DB::transaction(function () use ($table, $org, $data, $request, $audit) {
            DB::table('organizations')->where('id', $org->id)->lockForUpdate()->first();
            abort_unless(DB::table($table)->where('organization_id', $org->id)->where('id', $data['record_id'])->exists(), 404);
            $id = (string) Str::ulid();
            DB::table('sensitive_retention_holds')->insert(['id' => $id, 'organization_id' => $org->id, 'category' => $data['category'], 'record_id' => $data['record_id'], 'reason' => Crypt::encryptString(trim($data['reason'])), 'placed_by' => $request->user()->id, 'placed_at' => now(), 'released_by' => null, 'released_at' => null, 'release_reason' => null, 'created_at' => now(), 'updated_at' => now()]);
            $audit->record('privacy.sensitive_retention.hold_placed', $org->id, null, ['hold_id' => $id, 'category' => $data['category'], 'record_id' => $data['record_id']]);

            return $id;
        }, 3);

        return response()->json(['hold_id' => $id, 'status' => 'active'], 201)->header('Cache-Control', 'no-store, private');
    }

    public function releaseHold(Request $request, string $holdId, AuditLogger $audit)
    {
        $this->authorizeManager($request);
        $data = $request->validate(['release_reason' => 'required|string|min:8|max:2000']);
        $org = $request->attributes->get('organization');
        DB::transaction(function () use ($org, $holdId, $request, $data, $audit) {
            $hold = DB::table('sensitive_retention_holds')->where('organization_id', $org->id)->where('id', $holdId)->whereNull('released_at')->lockForUpdate()->first();
            abort_unless($hold, 404, 'پروندهٔ نگهداری فعال پیدا نشد.');
            DB::table('sensitive_retention_holds')->where('id', $holdId)->update(['released_by' => $request->user()->id, 'released_at' => now(), 'release_reason' => Crypt::encryptString(trim($data['release_reason'])), 'updated_at' => now()]);
            $audit->record('privacy.sensitive_retention.hold_released', $org->id, null, ['hold_id' => $holdId, 'category' => $hold->category, 'record_id' => $hold->record_id]);
        }, 3);

        return response()->json(['status' => 'released'])->header('Cache-Control', 'no-store, private');
    }

    private function decryptHoldText(?string $value, string $fallback): ?string
    {
        if ($value === null || $value === '') {
            return $value;
        }
        try {
            return Crypt::decryptString($value);
        } catch (\Throwable) {
            $payload = json_decode((string) base64_decode($value, true), true);

            // Preserve pre-encryption hold reasons, but never expose an unreadable ciphertext as if it were plain text.
            return is_array($payload) && isset($payload['iv'], $payload['value'], $payload['mac']) ? $fallback : $value;
        }
    }

    private function authorizeManager(Request $request): void
    {
        $m = $request->attributes->get('membership');
        abort_unless($request->user()?->is_platform_admin || in_array($m?->role_key, ['organization_admin', 'school_manager'], true), 403, 'فقط مدیر مدرسه می‌تواند دوره و legal hold را مدیریت کند.');
    }
}
