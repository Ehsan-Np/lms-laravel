<?php

namespace App\Http\Middleware;

use App\Models\Organization;
use App\Services\CustomizationService;
use Closure;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class ApplyCustomizationToApiMessages
{
    public function __construct(private readonly CustomizationService $customization) {}

    public function handle(Request $request, Closure $next): Response
    {
        try {
            $response = $next($request);
        } catch (\Throwable $error) {
            $handler = app(ExceptionHandler::class);
            $handler->report($error);
            $response = $handler->render($request, $error);
        }
        if (! str_contains((string) $response->headers->get('Content-Type'), 'application/json')) {
            return $response;
        }

        $payload = json_decode((string) $response->getContent(), true);
        if (! is_array($payload)) {
            return $response;
        }
        $organization = $request->attributes->get('organization');
        $organizationId = $organization instanceof Organization ? $organization->id : null;
        $overrides = $this->customization->textOverrides($organizationId);
        if ($overrides === []) {
            return $response;
        }

        $payload = $this->translateMessages($payload, $overrides);
        if ($response instanceof JsonResponse) {
            $response->setData($payload);
        } else {
            $response->setContent(json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PARTIAL_OUTPUT_ON_ERROR));
        }

        return $response;
    }

    /** @param array<mixed> $payload @param array<string, string> $overrides @return array<mixed> */
    private function translateMessages(array $payload, array $overrides, bool $insideErrors = false): array
    {
        foreach ($payload as $key => $value) {
            $isMessage = is_string($key) && in_array($key, ['message', 'error', 'notice', 'warning'], true);
            $isErrors = is_string($key) && in_array($key, ['errors', 'details'], true);
            if (is_string($value) && ($insideErrors || $isMessage)) {
                $normalized = preg_replace('/\s+/u', ' ', trim($value));
                $payload[$key] = $overrides[$normalized] ?? $value;
            } elseif (is_array($value) && ($insideErrors || $isErrors)) {
                $payload[$key] = $this->translateMessages($value, $overrides, true);
            }
        }

        return $payload;
    }
}
