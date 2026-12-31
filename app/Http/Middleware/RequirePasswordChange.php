<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class RequirePasswordChange
{
    public function handle(Request $request, Closure $next): Response
    {
        if ($request->user()?->password_change_required) {
            return response()->json(['message' => 'پیش از ادامه باید رمز عبور خود را تغییر دهید.', 'code' => 'password_change_required'], 423);
        }

        return $next($request);
    }
}
