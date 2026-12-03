<?php

namespace App\Http\Resources;

use App\Loyalty\Models\LoyaltyTransaction;
use App\Models\Order;
use App\Models\Payment;
use App\Payments\ShamCash;
use App\Services\OrderArchiver;
use App\Services\OrderTimeline;
use App\Services\StaffOrderStatusChanger;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class OrderResource extends JsonResource
{
    /** @var array<string, string> */
    public const PAYMENT_STATUS_LABELS = [
        'paid' => 'مدفوع',
        'refunded' => 'مُسترد',
        'failed' => 'فشل الدفع',
        'cancelled' => 'ملغي',
        'pending' => 'غير مدفوع',
        'unpaid' => 'غير مدفوع',
    ];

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
        $payment = $this->relationLoaded('payment') ? $this->payment : $this->payment()->first();
        // المسترد يبقى «مسترداً» (كان يظهر «مدفوع» لطلب رُدّ ماله)
        $paymentStatus = $this->payment_status ?? ($payment?->status ? (in_array($payment->status, ['paid', 'failed', 'cancelled', 'refunded'], true) ? $payment->status : 'pending') : 'unpaid');
        if (($payment?->status ?? null) === 'paid' && $paymentStatus !== 'refunded') {
            $paymentStatus = 'paid';
        }

        $data = [
            'id' => $this->id,
            'order_number' => $this->order_number,
            'status' => $this->status,
            'status_label' => __(Order::STATUS_LABELS[$this->status] ?? $this->status),
            'payment_status' => $paymentStatus,
            'payment_status_label' => __(self::PAYMENT_STATUS_LABELS[$paymentStatus] ?? 'غير مدفوع'),
            'payment_method' => $payment?->method, // cash_on_delivery | card | sham_cash | wallet
            'payment_method_label' => $payment ? Payment::methodLabel($payment->method) : null,
            // طلب ينتظر تحويل شام كاش: رقم المحفظة والمبلغ ورقم العملية المكتوب (لا يراه البائع)
            'sham_cash' => $this->sellerTotals === null && $payment?->method === ShamCash::METHOD && ($shamCash = ShamCash::instructions($this->resource))
                ? ['amount' => $shamCash['amount'] / 100] + $shamCash
                : null,
            // طلب بطاقة ينتظر الدفع: آخر وقت للدفع قبل الإلغاء التلقائي (لا يراه البائع)
            'card_payment_deadline' => $this->sellerTotals === null ? $this->cardPaymentDeadline()?->toIso8601String() : null,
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
            'payment' => $this->when($this->relationLoaded('payment'), fn () => $this->sellerTotals !== null
                // البائع يرى طريقة الدفع وحالته فقط، لا مرجع الدفعة وبوابتها للطلب كله
                ? ($payment ? ['method' => $payment->method, 'status' => $payment->status] : [])
                : new PaymentResource($payment)),
            // كل طرود الطلب (طرد لكل متجر)؛ قائمة فارغة إن لم تُحمَّل
            'shipments' => $this->relationLoaded('shipments')
                ? $this->shipments->each->setRelation('order', $this->resource)
                    ->map(fn ($shipment) => (new ShipmentResource($shipment))->forStaff($this->staffView))->values()
                : [],
            'created_at' => $this->created_at,
            'timeline' => $this->when($this->staffView, fn () => app(OrderTimeline::class)->forApi($this->resource)),
            'archive_blocker' => $this->when($this->staffView, fn () => $this->archived_at ? null : app(OrderArchiver::class)->blocker($this->resource)),
            // ما يقبله الخادم الآن (نفس StaffOrderStatusChanger)، فلا يعرض التطبيق حالة يرفضها
            'next_statuses' => $this->when($this->staffView, fn () => StaffOrderStatusChanger::nextStatuses($this->resource)),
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
