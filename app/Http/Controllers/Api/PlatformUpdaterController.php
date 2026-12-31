<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\WebUpdater;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Throwable;

class PlatformUpdaterController extends Controller
{
    public function show(Request $request, WebUpdater $updater): JsonResponse
    {
        $this->authorizePlatformAdmin($request);

        return response()->json(['updater' => $updater->status()])->header('Cache-Control', 'no-store, private');
    }

    public function upload(Request $request, WebUpdater $updater): JsonResponse
    {
        $this->authorizePlatformAdmin($request);
        $maxKilobytes = max(1024, (int) floor(config('updater.max_package_bytes', 314572800) / 1024));
        $request->validate(['package' => ['required', 'file', 'mimes:zip', 'max:'.$maxKilobytes]]);

        try {
            return response()->json(['message' => 'بستهٔ به‌روزرسانی بررسی شد.', 'prepared' => $updater->prepareUpload($request->file('package'))], 201)
                ->header('Cache-Control', 'no-store, private');
        } catch (Throwable $error) {
            return response()->json(['message' => $error->getMessage()], 422)->header('Cache-Control', 'no-store, private');
        }
    }

    public function download(Request $request, WebUpdater $updater): JsonResponse
    {
        $this->authorizePlatformAdmin($request);
        $data = $request->validate(['url' => ['required', 'url:https', 'max:2048']]);

        try {
            return response()->json(['message' => 'بسته از لینک امن دریافت و بررسی شد.', 'prepared' => $updater->prepareDownload($data['url'])], 201)
                ->header('Cache-Control', 'no-store, private');
        } catch (Throwable $error) {
            return response()->json(['message' => $error->getMessage()], 422)->header('Cache-Control', 'no-store, private');
        }
    }

    public function apply(Request $request, WebUpdater $updater): JsonResponse
    {
        $this->authorizePlatformAdmin($request);
        $data = $request->validate([
            'sha256' => ['required', 'string', 'size:64', 'regex:/\A[a-f0-9]{64}\z/i'],
            'confirm_backup' => ['required', 'accepted'],
            'confirm_text' => ['required', 'in:UPDATE'],
        ]);

        try {
            $result = $updater->apply($data['sha256'], (bool) $data['confirm_backup']);

            return response()->json(['message' => 'به‌روزرسانی کامل شد.', 'result' => $result, 'updater' => $updater->status()])
                ->header('Cache-Control', 'no-store, private');
        } catch (Throwable $error) {
            return response()->json(['message' => $error->getMessage()], 422)->header('Cache-Control', 'no-store, private');
        }
    }

    private function authorizePlatformAdmin(Request $request): void
    {
        abort_unless($request->user()?->is_platform_admin, 403, 'به‌روزرسانی فقط برای مدیر سامانه مجاز است.');
    }
}
