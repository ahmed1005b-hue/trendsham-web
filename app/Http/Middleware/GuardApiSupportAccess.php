<?php

namespace App\Http\Middleware;

use App\Services\SellerSupportAccess;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Laravel\Sanctum\PersonalAccessToken;
use Symfony\Component\HttpFoundation\Response;

/**
 * نسخة التطبيق من GuardSupportAccess: يحرس توكن «وضع الدعم» (موظف داخل لوحة متجر بإذن البائع) مع كل طلب:
 * - أنهى البائع الإذن، أو لم يعد الموظف في فريق الدعم: يُحذف التوكن ويُردّ 409 بالرمز support_access_ended.
 * - الخروج من لوحة المتجر (أو تسجيل الخروج): يُحذف التوكن ويُسجَّل الخروج.
 * - مسار خارج SellerSupportAccess::ALLOWED_API_ROUTES يحتاج دخولاً: ممنوع (403).
 * - تغيير نجح: يُسجَّل باسم الموظف في سجل الفريق ويراه البائع (بلا اسمه).
 * - انتهاء مدة التوكن يرفضه Sanctum نفسه (401).
 */
class GuardApiSupportAccess
{
    public const ENDED_CODE = 'support_access_ended';

    public function __construct(private SellerSupportAccess $access) {}

    /**
     * @param  Closure(Request): (Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        if ($request->bearerToken() === null) {
            return $next($request);
        }

        $token = Auth::guard('sanctum')->user()?->currentAccessToken();
        $support = $token instanceof PersonalAccessToken ? $this->access->fromToken($token) : null;
        if ($support === null) {
            return $next($request);
        }

        $route = $request->route();

        if (! $this->access->tokenStillAllowed($token, $support)) {
            $token->delete();

            return $this->ended(__('أنهى البائع إذن الدخول إلى لوحة متجره.'));
        }

        if ($route !== null && in_array($this->access->apiRouteKey($route), SellerSupportAccess::LEAVE_API_ROUTES, true)) {
            $this->access->leaveApp($token, $support);

            return $this->ended(__('خرجت من لوحة المتجر.'), 200);
        }

        if (! $this->access->apiRouteAllowed($route)) {
            return response()->json(['message' => __('هذه الصفحة غير متاحة لفريق الدعم داخل لوحة المتجر.')], 403);
        }

        $response = $next($request);

        if (! $request->isMethodSafe() && $response->getStatusCode() < 400) {
            $this->access->recordChange($request, $support);
        }

        return $response;
    }

    private function ended(string $message, int $status = 409): JsonResponse
    {
        return response()->json(['message' => $message, 'code' => self::ENDED_CODE], $status);
    }
}
