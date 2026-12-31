<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Organization;
use App\Services\AuditLogger;
use App\Services\CustomizationService;
use App\Services\TenantDomainResolver;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class CustomizationController extends Controller
{
    public function public(Request $request, TenantDomainResolver $domains, CustomizationService $customization)
    {
        $domainOrganization = $domains->host($request);
        $requestedOrganization = $request->query('organization_id');
        if ($domainOrganization && $requestedOrganization && $requestedOrganization !== $domainOrganization->id) {
            abort(421, 'دامنهٔ درخواست با سازمان انتخاب‌شده سازگار نیست.');
        }
        $organization = $domainOrganization;
        if (! $organization && is_string($requestedOrganization) && preg_match('/\\A[0-9A-HJKMNP-TV-Z]{26}\\z/i', $requestedOrganization) === 1) {
            $organization = Organization::query()->whereKey($requestedOrganization)->where('status', 'active')->first();
        }

        return response()->json($customization->publicPayload($organization))
            ->header('Cache-Control', 'no-store, private')
            ->header('Vary', 'Host');
    }

    public function tenantShow(Request $request, CustomizationService $customization)
    {
        $organization = $this->tenantOrganization($request);
        $this->ensureTenantAdministrator($request);

        return response()->json([
            'organization' => ['id' => $organization->id, 'name' => $organization->name, 'domain' => $organization->domain],
            'branding' => $customization->branding($organization),
            'text_overrides' => $customization->textOverrides($organization->id),
        ]);
    }

    public function tenantBranding(Request $request, CustomizationService $customization, AuditLogger $audit)
    {
        $organization = $this->tenantOrganization($request);
        $this->ensureTenantAdministrator($request);
        $submittedBranding = $this->validateBranding($request, $customization);
        $existingBranding = is_array($organization->branding) ? $organization->branding : [];
        $branding = $customization->sanitizeBranding(array_replace($existingBranding, $submittedBranding));
        $organization->forceFill(['branding' => $branding])->save();
        $audit->record('organization.branding_updated', $organization->id, $organization, ['changed_fields' => array_keys($submittedBranding)]);

        return response()->json(['branding' => $customization->branding($organization->fresh())]);
    }

    public function tenantText(Request $request, CustomizationService $customization, AuditLogger $audit)
    {
        $organization = $this->tenantOrganization($request);
        $this->ensureTenantAdministrator($request);
        $data = $this->validateText($request);
        $customization->saveText($organization->id, $data['source_text'], $data['replacement_text'] ?? '', $data['locale'], $request->user()->id);
        $audit->record('organization.text_override_updated', $organization->id, $organization, ['locale' => $data['locale'], 'source_hash' => $customization->sourceHash($data['source_text'])]);

        return response()->json(['text_overrides' => $customization->textOverrides($organization->id)]);
    }

    public function platformShow(Request $request, CustomizationService $customization)
    {
        $this->ensurePlatformAdministrator($request);

        return response()->json([
            'branding' => $customization->branding(null),
            'text_overrides' => $customization->textOverrides(null),
        ]);
    }

    public function platformBranding(Request $request, CustomizationService $customization, AuditLogger $audit)
    {
        $this->ensurePlatformAdministrator($request);
        $submittedBranding = $this->validateBranding($request, $customization);
        $branding = $customization->sanitizeBranding(array_replace($customization->branding(null), $submittedBranding));
        DB::table('platform_customization_settings')->updateOrInsert(
            ['setting_key' => 'branding'],
            ['setting_value' => json_encode($branding, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR), 'updated_by' => $request->user()->id, 'updated_at' => now(), 'created_at' => now()],
        );
        $audit->record('platform.branding_updated', null, null, ['changed_fields' => array_keys($branding)]);

        return response()->json(['branding' => $customization->branding(null)]);
    }

    public function platformText(Request $request, CustomizationService $customization, AuditLogger $audit)
    {
        $this->ensurePlatformAdministrator($request);
        $data = $this->validateText($request);
        $customization->saveText(CustomizationService::PLATFORM_SCOPE, $data['source_text'], $data['replacement_text'] ?? '', $data['locale'], $request->user()->id);
        $audit->record('platform.text_override_updated', null, null, ['locale' => $data['locale'], 'source_hash' => $customization->sourceHash($data['source_text'])]);

        return response()->json(['text_overrides' => $customization->textOverrides(null)]);
    }

    private function tenantOrganization(Request $request): Organization
    {
        $organization = $request->attributes->get('organization');
        abort_unless($organization instanceof Organization, 400, 'سازمان فعال درخواست مشخص نشده است.');

        return $organization;
    }

    private function ensureTenantAdministrator(Request $request): void
    {
        if ($request->user()?->is_platform_admin) {
            return;
        }
        $organization = $this->tenantOrganization($request);
        $membership = $request->attributes->get('membership');
        abort_unless(
            $membership !== null
            && $membership->organization_id === $organization->id
            && $membership->status === 'active'
            && in_array($membership->role_key, ['organization_admin', 'school_manager'], true),
            403,
        );
    }

    private function ensurePlatformAdministrator(Request $request): void
    {
        abort_unless($request->user()?->is_platform_admin, 403);
    }

    /** @return array<string, mixed> */
    private function validateBranding(Request $request, CustomizationService $customization): array
    {
        $data = $request->validate([
            'app_name' => ['sometimes', 'string', 'max:180'],
            'tagline' => ['sometimes', 'string', 'max:180'],
            'logo_url' => ['sometimes', 'string', 'max:242'],
            'favicon_url' => ['sometimes', 'string', 'max:242'],
            'primary_color' => ['sometimes', 'regex:/^#[0-9a-fA-F]{6}$/'],
            'accent_color' => ['sometimes', 'regex:/^#[0-9a-fA-F]{6}$/'],
            'font_family' => ['sometimes', 'string', 'max:80', 'regex:/^[A-Za-z0-9 _-]*$/'],
            'login_title' => ['sometimes', 'string', 'max:180'],
            'footer_text' => ['sometimes', 'string', 'max:500'],
        ]);
        $safe = $customization->sanitizeBranding($data);
        foreach (['logo_url', 'favicon_url'] as $field) {
            if (array_key_exists($field, $data) && trim((string) $data[$field]) !== '' && ($safe[$field] ?? '') !== trim((string) $data[$field])) {
                throw ValidationException::withMessages([$field => 'مسیر تصویر باید یک مسیر نسبی امن در همین سایت باشد.']);
            }
        }

        return $safe;
    }

    /** @return array{source_text: string, replacement_text?: string, locale: string} */
    private function validateText(Request $request): array
    {
        return $request->validate([
            'source_text' => ['required', 'string', 'min:1', 'max:2000'],
            'replacement_text' => ['present', 'nullable', 'string', 'max:2000'],
            'locale' => ['sometimes', 'string', 'in:fa'],
        ]) + ['locale' => 'fa'];
    }
}
