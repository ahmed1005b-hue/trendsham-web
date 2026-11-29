<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Admin\PaymentController as WebPaymentController;
use App\Http\Resources\OrderResource;
use App\Models\Order;
use App\Models\Payment;
use App\Services\OrderRefundCanceller;
use App\Services\PaymentRefunds;
use App\Services\PaymentService;
use Illuminate\Http\Request;

/**
 * تأكيد الدفع يدوياً أو تعليمه كفاشل من التطبيق؛ المنطق نفسه في متحكم الويب (PaymentService::apply).
 */
class PaymentController extends WebPaymentController
{
    public function markPaid(Request $request, Order $order, PaymentService $svc)
    {
        parent::markPaid($request, $order, $svc);

        return $this->order($order);
    }

    /** GET /admin/payments/refunds — دفعات تحتاج استرجاعاً */
    public function refunds(PaymentRefunds $refunds)
    {
        return response()->json([
            'data' => $refunds->pending()->limit(100)->get()->map(fn (Payment $p) => [
                'id' => $p->id,
                'amount' => (float) $p->amount / 100,
                'reason' => PaymentRefunds::reason($p),
                'gateway_txn_id' => $p->gateway_txn_id,
                'paid_at' => $p->paid_at,
                'order_id' => $p->order_id,
                'order_number' => $p->order?->order_number,
                'customer_name' => $p->order?->user?->name,
                'customer_phone' => $p->order?->user?->phone,
            ])->values(),
            'methods' => collect(OrderRefundCanceller::METHODS)->map(fn ($label) => __($label)),
        ]);
    }

    /** POST /admin/payments/{payment}/refunded {method, note?} */
    public function refunded(Request $request, Payment $payment, PaymentRefunds $refunds)
    {
        $validated = $request->validate([
            'method' => ['required', 'string'],
            'note' => ['nullable', 'string', 'max:500'],
        ]);

        try {
            $refunds->markRefunded($request->user(), $payment, $validated['method'], $validated['note'] ?? null);
        } catch (\DomainException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json(['message' => __('سُجّل رد المبلغ وأُبلغ الزبون.')]);
    }

    public function markFailed(Request $request, Order $order)
    {
        parent::markFailed($request, $order);

        return $this->order($order);
    }

    private function order(Order $order): OrderResource
    {
        return new OrderResource($order->fresh(['items.vendor', 'payment', 'shipments.shippingCompany', 'shipments.seller', 'user']));
    }
}
