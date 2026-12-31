<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\AuditLogger;
use App\Services\FeatureRegistry;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class OrganizationFeatureController extends Controller
{
    public function publicCatalog(Request $request, FeatureRegistry $features)
    {
        $catalog = $features->catalog($request->attributes->get('organization'));
        $modules = [];
        foreach ($catalog as $key => $item) {
            $modules[$key] = ['label' => $item['label'], 'enabled' => $item['enabled']];
        }

        return response()->json(['modules' => $modules]);
    }

    public function index(Request $request, FeatureRegistry $features)
    {
        $this->authorizeFeatureManagement($request);

        return response()->json(['modules' => $features->catalog($request->attributes->get('organization'))]);
    }

    public function update(Request $request, FeatureRegistry $features, AuditLogger $audit)
    {
        $this->authorizeFeatureManagement($request);
        $data = $request->validate([
            'features' => ['required', 'array', 'min:1', 'max:30'],
            'features.*' => ['required', 'boolean'],
        ]);
        $organization = $request->attributes->get('organization');

        foreach ($data['features'] as $key => $enabled) {
            $definition = config("features.modules.{$key}");
            if (! is_array($definition) || ! ($definition['tenant_toggleable'] ?? false)) {
                throw ValidationException::withMessages(["features.{$key}" => 'این ماژول قابل تنظیم برای سازمان نیست.']);
            }
            if (! ($definition['enabled'] ?? false) && filter_var($enabled, FILTER_VALIDATE_BOOLEAN)) {
                throw ValidationException::withMessages(["features.{$key}" => 'ماژول در سطح سامانه غیرفعال است و سازمان نمی‌تواند آن را فعال کند.']);
            }
        }

        $catalog = DB::transaction(function () use ($organization, $data, $features) {
            $locked = $organization->newQuery()->whereKey($organization->getKey())->lockForUpdate()->firstOrFail();

            return $features->updateOrganization($locked, array_map(
                static fn ($enabled) => filter_var($enabled, FILTER_VALIDATE_BOOLEAN),
                $data['features'],
            ));
        }, 3);

        $audit->record('organization.features.updated', $organization->id, $organization, [
            'modules' => array_keys($data['features']),
        ]);

        return response()->json(['modules' => $catalog]);
    }

    private function authorizeFeatureManagement(Request $request): void
    {
        $membership = $request->attributes->get('membership');
        abort_unless(
            $request->user()?->is_platform_admin
                || in_array($membership?->role_key, ['organization_admin', 'school_manager'], true),
            403,
            'فقط مدیر سازمان می‌تواند وضعیت ماژول‌ها را تغییر دهد.',
        );
    }
}
