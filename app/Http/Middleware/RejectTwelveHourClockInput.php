<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class RejectTwelveHourClockInput
{
    public function handle(Request $request, Closure $next): Response
    {
        $invalid = [];
        $walk = function (array $values, string $prefix = '') use (&$walk, &$invalid): void {
            foreach ($values as $key => $value) {
                $field = $prefix === '' ? (string) $key : $prefix.'.'.$key;
                if (is_array($value)) {
                    $walk($value, $field);
                    continue;
                }
                if (! is_string($value) || ! preg_match('/(?:^|_)(?:at|time|until)$/i', (string) $key)) {
                    continue;
                }
                if (preg_match('/\b(?:am|pm)\b/i', $value)) {
                    $invalid[] = $field;
                }
            }
        };
        $walk($request->all());

        if ($invalid !== []) {
            return new JsonResponse([
                'message' => 'قالب ۱۲ساعته برای فیلد زمان پذیرفته نیست؛ از قالب ۲۴ساعته استفاده کنید.',
                'errors' => array_fill_keys($invalid, ['زمان باید در قالب ۲۴ساعته وارد شود.']),
            ], 422, ['Cache-Control' => 'no-store']);
        }

        return $next($request);
    }
}
