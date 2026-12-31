<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Organization;
use App\Services\DemoSettingsService;
use Illuminate\Http\Request;

class DemoController extends Controller
{
    public function accounts(Request $request, DemoSettingsService $settings)
    {
        abort_unless($settings->isEnabled(), 404);
        $organization = Organization::query()
            ->where('slug', config('demo.organization_slug'))
            ->where('status', 'active')
            ->first();
        abort_unless($organization, 404);

        return response()->json([
            'organization' => ['id' => $organization->id, 'name' => $organization->name],
            ...$settings->publicPayload(),
        ])->header('Cache-Control', 'no-store, private')
            ->header('X-Robots-Tag', 'noindex, nofollow');
    }
}
