<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\OrganizationRetentionPolicy;
use App\Services\AuditLogger;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class RetentionPolicyController extends Controller
{
    public function show(Request $request)
    {
        $this->authorizeManage($request);
        $organization = $request->attributes->get('organization');
        $policy = OrganizationRetentionPolicy::where('organization_id', $organization->id)->first();

        return response()->json(['policy' => $policy ? ($policy->toArray() + ['configured' => true]) : \App\Services\SchoolPolicyDefaults::for('retention')])->header('Cache-Control', 'no-store, private');
    }

    public function save(Request $request, AuditLogger $audit)
    {
        $this->authorizeManage($request);
        $data = $request->validate([
            'family_documents_days' => 'present|nullable|integer|min:1|max:36500',
            'deleted_messages_days' => 'present|nullable|integer|min:1|max:36500',
            'approved_for_permanent_deletion' => 'required|boolean',
        ]);
        $organization = $request->attributes->get('organization');
        $approved = filter_var($data['approved_for_permanent_deletion'], FILTER_VALIDATE_BOOLEAN);
        $hasAnyRetention = $data['family_documents_days'] !== null || $data['deleted_messages_days'] !== null;
        abort_if($approved && ! $hasAnyRetention, 422, 'برای تأیید اجرای نگهداری، دست‌کم یک دورهٔ نگهداری باید تعیین شود.');

        $policy = DB::transaction(function () use ($organization, $request, $data, $approved, $audit) {
            DB::table('organizations')->where('id', $organization->id)->lockForUpdate()->first();
            $policy = OrganizationRetentionPolicy::where('organization_id', $organization->id)->lockForUpdate()->first();
            $approvedAt = $approved ? now() : null;
            if (! $policy) {
                $policy = OrganizationRetentionPolicy::create([
                    'id' => (string) Str::ulid(),
                    'organization_id' => $organization->id,
                    'family_documents_days' => $data['family_documents_days'],
                    'deleted_messages_days' => $data['deleted_messages_days'],
                    'approved_for_permanent_deletion' => $approved,
                    'approved_at' => $approvedAt,
                    'updated_by' => $request->user()->id,
                ]);
            } else {
                $policy->fill([
                    'family_documents_days' => $data['family_documents_days'],
                    'deleted_messages_days' => $data['deleted_messages_days'],
                    'approved_for_permanent_deletion' => $approved,
                    'approved_at' => $approvedAt,
                    'updated_by' => $request->user()->id,
                ])->save();
            }
            $audit->record('privacy.retention_policy.updated', $organization->id, $policy, [
                'family_documents_days' => $policy->family_documents_days,
                'deleted_messages_days' => $policy->deleted_messages_days,
                'approved_for_permanent_deletion' => $policy->approved_for_permanent_deletion,
            ]);

            return $policy->fresh();
        }, 3);

        return response()->json(['policy' => $policy->toArray() + ['configured' => true]])->header('Cache-Control', 'no-store, private');
    }

    private function authorizeManage(Request $request): void
    {
        $membership = $request->attributes->get('membership');
        abort_unless(
            $request->user()?->is_platform_admin
                || in_array($membership?->role_key, ['organization_admin', 'school_manager'], true),
            403,
            'فقط مدیر مدرسه/سازمان می‌تواند سیاست نگهداری داده را مدیریت کند.'
        );
    }
}
