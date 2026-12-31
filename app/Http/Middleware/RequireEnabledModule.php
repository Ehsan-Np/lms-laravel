<?php

namespace App\Http\Middleware;

use App\Models\Exam;
use App\Models\ExamAttempt;
use App\Models\ExamQuestionAsset;
use App\Models\Organization;
use App\Services\FeatureRegistry;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class RequireEnabledModule
{
    public function __construct(private readonly FeatureRegistry $features) {}

    public function handle(Request $request, Closure $next): Response
    {
        $route = $request->route();
        $action = $route?->getActionName();
        $bypass = config('features.bypass_actions', []);
        if (! is_string($action) || in_array($action, $bypass, true)) {
            return $next($request);
        }

        $module = config('features.actions.'.$action);
        if (! is_string($module) || $module === '') {
            return $next($request);
        }

        $organization = $request->attributes->get('organization');
        if (! $organization instanceof Organization) {
            $organization = $this->resolveOrganization($request, $module);
            if ($organization) {
                $request->attributes->set('organization', $organization);
            }
        }

        if (! $this->features->enabled($module, $organization)) {
            return response()->json([
                'message' => 'این قابلیت فعال نیست.',
                'module' => $module,
                'disabled' => true,
            ], 404)->header('Cache-Control', 'no-store, private');
        }

        return $next($request);
    }

    private function resolveOrganization(Request $request, string $module): ?Organization
    {
        $route = $request->route();
        $organizationId = $route?->parameter('organizationId');
        if (is_string($organizationId) && $organizationId !== '') {
            return Organization::query()->whereKey($organizationId)->first();
        }

        if ($module === 'families') {
            $slug = $request->input('organization_slug');
            if (! is_string($slug) && is_string($request->input('payload'))) {
                try {
                    $payload = json_decode($request->input('payload'), true, 512, JSON_THROW_ON_ERROR);
                    $slug = is_array($payload) ? ($payload['organization_slug'] ?? null) : null;
                } catch (\JsonException) {
                    $slug = null;
                }
            }
            if (is_string($slug) && $slug !== '') {
                return Organization::query()->where('slug', $slug)->first();
            }
        }

        if ($module === 'exams') {
            $assetId = $route?->parameter('asset');
            $asset = $assetId instanceof ExamQuestionAsset
                ? $assetId
                : (is_string($assetId) && $assetId !== '' ? ExamQuestionAsset::query()->whereKey($assetId)->first() : null);
            if ($asset) {
                return Organization::query()->whereKey($asset->organization_id)->first();
            }
            $shareToken = $route?->parameter('shareToken');
            if (is_string($shareToken) && preg_match('/^[A-Za-z0-9_-]{24,128}$/', $shareToken)) {
                $hash = hash_hmac('sha256', 'exam-link:'.$shareToken, (string) config('app.key'));
                $exam = Exam::query()->where('guest_link_hash', $hash)->first();
                if ($exam) {
                    return Organization::query()->whereKey($exam->organization_id)->first();
                }
            }
            $attemptId = $route?->parameter('attemptId');
            if (is_string($attemptId) && $attemptId !== '') {
                $attempt = ExamAttempt::query()->with('exam:id,organization_id')->whereKey($attemptId)->first();
                if ($attempt?->exam) {
                    return Organization::query()->whereKey($attempt->exam->organization_id)->first();
                }
            }
        }

        return null;
    }
}
