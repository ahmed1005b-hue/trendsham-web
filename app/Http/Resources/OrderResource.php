<?php

namespace App\Http\Resources;

use App\Loyalty\Models\LoyaltyTransaction;
use App\Services\OrderArchiver;
use App\Services\OrderTimeline;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class OrderResource extends JsonResource
{
    /** صفحة الطلب للمدير والموظف: السجل الزمني وهل يُؤرشف. */
    private bool $staffView = false;

    /**
     * صفحة الطلب للبائع: مبالغ طرده وحده، لا مبالغ الطلب كله ولا نقاط الزبون ورصيده.
     *
     * @var array{subtotal: int, discount: int, shipping_fee: int, total: int}|null
     */
    private ?array $sellerTotals = null;

    public function forStaff(): static
    {
        $this->staffView = true;

        return $this;
    }

    /** @param  array{subtotal: int, discount: int, shipping_fee: int, total: int}  $parcelTotals  من SellerOrderService::parcelTotals */
    public function forSeller(array $parcelTotals): static
    {
        $this->sellerTotals = $parcelTotals;

        return $this;
    }

    public function toArray(Request $request): array
    {
        $payment = $this->whenLoaded('payment') ? $this->payment : $this->payment()->first();
        $paymentStatus = $this->payment_status ?? ($payment?->status ? (in_array($payment->status, ['paid', 'failed', 'cancelled', 'refunded'], true) ? ($payment->status === 'paid' ? 'paid' : ($payment->status === 'refunded' ? 'paid' : $payment->status)) : 'pending') : 'unpaid');
        if (($payment?->status ?? null) === 'paid') {
            $paymentStatus = 'paid';
        }
        if (($this->payment_status ?? null) === 'paid') {
            $paymentStatus = 'paid';
        }

        $data = [
            'id' => $this->id,
            'order_number' => $this->order_number,
            'status' => $this->status,
            'payment_status' => $paymentStatus,
            'payment_method' => $payment?->method, // cash_on_delivery | card | wallet
            'archived_at' => $this->archived_at,
            'subtotal' => $this->subtotal / 100,
            'shipping_fee' => $this->shipping_fee / 100,
            'discount_amount' => $this->discount_amount / 100,
            'points_redeemed' => (int) $this->points_redeemed,   // نقاط الولاء المستخدمة
            'points_discount' => $this->points_discount / 100,
            'gift_balance_used' => (int) $this->gift_balance_used / 100,
            'points_earned' => (int) LoyaltyTransaction::where('order_id', $this->id)->where('type', 'earn')->value('points'),
            'total' => $this->total / 100,
            'currency' => 'SYP',
            'shipping_name' => $this->shipping_name,
            'shipping_phone' => $this->shipping_phone,
            'shipping_address' => $this->shipping_address,
            'delivery_method' => $this->delivery_method ?? 'home', // home | center
            'pickup_center' => $this->pickupCenter ? [
                'id' => $this->pickupCenter->id, 'name' => $this->pickupCenter->name,
                'address' => $this->pickupCenter->address, 'phone' => $this->pickupCenter->phone, 'hours' => $this->pickupCenter->hours,
            ] : null,
            'shipping_debt_charged' => (int) $this->shipping_debt_charged / 100, // أجرة طلب رُفض سابقاً أُضيفت لهذا الطلب
            'refused' => $this->refused_at !== null,
            // المدفوع لا يلغيه الزبون وحده: يلغيه المدير مع رد المال
            'can_be_cancelled' => $this->status === 'pending' && ! $this->needsRefundBeforeCancel(),
            'needs_refund_before_cancel' => $this->needsRefundBeforeCancel(),
            'items' => OrderItemResource::collection($this->whenLoaded('items')),
            'payment' => new PaymentResource($this->whenLoaded('payment')),
            // المتحكمات تحمّل shipment (مفرد) غالباً؛ نعرضها ضمن shipments ليقرأها التطبيق.
            'shipments' => $this->relationLoaded('shipments')
                ? ShipmentResource::collection($this->shipments->each->setRelation('order', $this->resource))
                : ShipmentResource::collection($this->relationLoaded('shipment') && $this->shipment ? collect([$this->shipment]) : collect()),
            'created_at' => $this->created_at,
            'timeline' => $this->when($this->staffView, fn () => app(OrderTimeline::class)->forApi($this->resource)),
            'archive_blocker' => $this->when($this->staffView, fn () => $this->archived_at ? null : app(OrderArchiver::class)->blocker($this->resource)),
        ];

        if ($this->sellerTotals !== null) {
            $data = array_merge($data, [
                'subtotal' => $this->sellerTotals['subtotal'] / 100,
                'shipping_fee' => $this->sellerTotals['shipping_fee'] / 100,
                'discount_amount' => $this->sellerTotals['discount'] / 100,
                'total' => $this->sellerTotals['total'] / 100,
                'points_redeemed' => 0,
                'points_discount' => 0,
                'gift_balance_used' => 0,
                'points_earned' => 0,
                'shipping_debt_charged' => 0,
            ]);
        }

        return $data;
    }
}
