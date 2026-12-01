<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Models\SellerProfile;
use App\Services\SellerSupportAccess;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * التطبيق: فريق الدعم (المدير والموظف في قسم الدعم) يفتح لوحة متجر سمح بائعه بذلك، ثم يخرج منها.
 * الدخول يعطي توكناً محدود المدة على حساب البائع يحرسه GuardApiSupportAccess مع كل طلب.
 */
class SupportAccessController extends Controller
{
    public function __construct(private SellerSupportAccess $access) {}

    /** POST /api/v1/{admin|employee}/stores/{store}/support-access */
    public function enter(Request $request, SellerProfile $store): JsonResponse
    {
        $session = $this->access->enterApp($request->user(), $store);

        return response()->json([
            'message' => __('فتحت لوحة المتجر. كل ما تفعله داخلها يُسجَّل باسمك ويراه البائع.'),
            'data' => [
                'token' => $session['token'],
                'expires_at' => $session['expires_at']->toISOString(),
                'store' => ['id' => $store->id, 'store_name' => $store->store_name],
            ],
        ]);
    }

    /** POST /api/v1/support-access/leave: خارج وضع الدعم لا شيء يُغلق (داخله يعالجه GuardApiSupportAccess). */
    public function leave(): JsonResponse
    {
        return response()->json(['message' => __('خرجت من لوحة المتجر.')]);
    }
}
