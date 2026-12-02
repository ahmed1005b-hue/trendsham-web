<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Resources\OrderResource;
use App\Models\Order;
use App\Payments\ShamCash;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** POST /api/v1/orders/{order}/sham-cash {reference}: رقم عملية تحويل شام كاش من التطبيق. */
class ShamCashController extends Controller
{
    public function store(Request $request, Order $order, ShamCash $shamCash): OrderResource|JsonResponse
    {
        abort_unless($order->user_id === $request->user()->id, 404);
        $validated = $request->validate(ShamCash::referenceRules(), ShamCash::referenceMessages());

        try {
            $shamCash->submitReference($request->user(), $order, $validated['reference']);
        } catch (\DomainException $e) {
            return response()->json(['message' => $e->getMessage()], 409);
        }

        return (new OrderResource($order->fresh(['items.review', 'items.product.primaryImage', 'items.product.images', 'items.product.activeDailyDeal', 'items.vendor', 'payment', 'shipments.seller', 'shipments.shippingCompany'])))
            ->additional(['message' => __('وصلنا رقم العملية. سنتأكد من التحويل ونبدأ تجهيز طلبك.')]);
    }
}
