<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Laravel\Sanctum\PersonalAccessToken;
use Symfony\Component\HttpFoundation\Response;

/**
 * دخول التطبيق ينتهي إن لم يُستعمل الحساب IDLE_DAYS يوماً.
 * كل استعمال يمدّد المهلة (مرة باليوم على الأكثر)، فمن يفتح التطبيق لا يخرج أبداً.
 * توكن «وضع الدعم» له مدته القصيرة الخاصة فلا يُمدَّد.
 */
class ExtendAppToken
{
    public const IDLE_DAYS = 90;

    public const TOKEN_NAME = 'mobile-app';

    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);

        $token = $request->user()?->currentAccessToken();
        if ($token instanceof PersonalAccessToken && $token->name === self::TOKEN_NAME
            && ($token->expires_at === null || $token->expires_at->lt(now()->addDays(self::IDLE_DAYS - 1)))) {
            $token->forceFill(['expires_at' => now()->addDays(self::IDLE_DAYS)])->save();
        }

        return $response;
    }
}
