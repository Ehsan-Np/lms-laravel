<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\AuditLogger;
use App\Services\DemoSettingsService;
use App\Services\DemoWorkspaceManager;
use Illuminate\Http\Request;

class DemoSettingsController extends Controller
{
    public function show(Request $request, DemoSettingsService $settings, DemoWorkspaceManager $workspace)
    {
        $this->authorizePlatform($request);

        return response()->json([
            'settings' => $settings->settings(),
            'workspace' => $workspace->status(),
            'environment_allows_demo' => (bool) config('demo.enabled'),
            'reset_allowed' => (bool) config('demo.reset_enabled'),
            'roles' => collect(config('demo.accounts', []))->map(fn (array $account) => [
                'role' => $account['role'], 'name' => $account['name'],
            ])->values(),
        ]);
    }

    public function update(Request $request, DemoSettingsService $settings, AuditLogger $audit)
    {
        $this->authorizePlatform($request);
        $valid = $request->validate([
            'demo_enabled' => ['sometimes', 'boolean'],
            'login_panel_enabled' => ['sometimes', 'boolean'],
            'customization_enabled' => ['sometimes', 'boolean'],
            'accounts' => ['sometimes', 'array', 'max:20'],
            'accounts.*' => ['array'],
            'accounts.*.show_username' => ['sometimes', 'boolean'],
            'accounts.*.show_password' => ['sometimes', 'boolean'],
        ]);
        $updated = $settings->update($valid, $request->user()->id);
        $audit->record('platform.demo_settings_updated', null, null, [
            'demo_enabled' => $updated['demo_enabled'],
            'login_panel_enabled' => $updated['login_panel_enabled'],
            'customization_enabled' => $updated['customization_enabled'],
            'visible_roles_count' => count(array_filter($updated['accounts'], fn (array $flags) => $flags['show_username'] || $flags['show_password'])),
        ]);

        return response()->json(['settings' => $updated]);
    }

    public function import(Request $request, DemoWorkspaceManager $workspace)
    {
        $this->authorizePlatform($request);
        $organization = $workspace->import();

        return response()->json(['workspace' => ['imported' => true, 'organization' => ['id' => $organization->id, 'name' => $organization->name]]], 201)
            ->header('Cache-Control', 'no-store, private');
    }

    public function reset(Request $request, DemoWorkspaceManager $workspace)
    {
        $this->authorizePlatform($request);
        abort_unless(config('demo.reset_enabled'), 403, 'DEMO_RESET_ENABLED باید برای reset صریح دمو در میزبان فعال باشد.');
        $organization = $workspace->reset();

        return response()->json(['workspace' => ['imported' => true, 'organization' => ['id' => $organization->id, 'name' => $organization->name]]])
            ->header('Cache-Control', 'no-store, private');
    }

    public function remove(Request $request, DemoWorkspaceManager $workspace)
    {
        $this->authorizePlatform($request);
        abort_unless(config('demo.reset_enabled'), 403, 'DEMO_RESET_ENABLED باید برای حذف صریح دمو در میزبان فعال باشد.');
        $removed = $workspace->remove();

        return response()->json(['removed' => $removed, 'workspace' => $workspace->status()])
            ->header('Cache-Control', 'no-store, private');
    }

    private function authorizePlatform(Request $request): void
    {
        abort_unless($request->user()?->is_platform_admin, 403);
    }
}
