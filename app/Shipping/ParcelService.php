<?php

namespace App\Shipping;

use App\Coupons\CouponRedeemer;
use App\GiftCards\GiftCardService;
use App\Loyalty\LoyaltyLedger;
use App\Models\AppNotification;
use App\Models\Order;
use App\Models\Shipment;
use App\Returns\Models\ReturnRequest;
use App\Services\DailyDealQuota;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * طرد لكل متجر داخل الطلب. هنا وحده يتغيّر طرد ويُحسب أثره:
 *  - تسليم الطرد: تُضاف أرباح بنوده لمحفظة بائعه.
 *  - إلغاء الطرد: تعود بنوده للمخزون وتُعكس أرباحها، ويُطرح من الطلب ما يخصه؛
 *    ما دُفع مسبقاً عنه يعود لرصيد الهدايا (ومن يريده على بطاقته يطلبه من الإدارة).
 *  - حالة الطلب الكاملة تُحسب من حالات طروده، ومعها آثار الطلب (النقاط، الدعوة، الكوبون...).
 * المبالغ بالوحدة الصغرى ×100.
 */
class ParcelService
{
    /** ترتيب التقدّم؛ «في الطريق» بمنزلة «تم الشحن» */
    public const RANK = ['pending' => 0, 'processing' => 1, 'shipped' => 2, 'in_transit' => 2, 'delivered' => 3];

    public function __construct(
        private readonly GiftCardService $gifts,
        private readonly DailyDealQuota $deals,
        private readonly SellerCashSettlement $cash,
    ) {}

    /**
     * يتأكد أن لكل متجر في الطلب طرداً (طلبات قديمة أو أُنشئت دون طرود)، ويعيدها مفهرسة بالمتجر.
     *
     * @return Collection<int, Shipment>
     */
    public function ensureFor(Order $order): Collection
    {
        $parcels = $order->shipments()->get()->keyBy('seller_profile_id');
        $vendors = $order->items()->whereNotNull('vendor_id')->distinct()->orderBy('vendor_id')->pluck('vendor_id');

        foreach ($vendors as $vendorId) {
            if (! $parcels->has($vendorId)) {
                $first = $parcels->isEmpty();
                $parcels[$vendorId] = Shipment::firstOrCreate(
                    ['order_id' => $order->id, 'seller_profile_id' => $vendorId],
                    [
                        'status' => $this->statusFromOrder($order->status),
                        // طلب بلا طرود: أجرته كلها على أول طرد
                        'shipping_fee' => $first ? (int) $order->shipping_fee : 0,
                        'shipping_cost' => $first ? (int) max($order->shipping_cost, $order->shipping_fee) : 0,
                    ],
                );
            }
        }

        return $parcels;
    }

    /**
     * عند إنشاء الطلب: طرد لكل متجر بأجرته. خصم الشحن (كوبون شحن مجاني) يُطرح من الطرود بالترتيب.
     *
     * @param  list<array{vendor_id: int, fee: int, mode?: string}>  $parcels  من ShippingQuote
     */
    public function createForCheckout(Order $order, array $parcels, int $shippingDiscount): void
    {
        $left = max(0, $shippingDiscount);
        foreach ($parcels as $parcel) {
            $off = min($left, (int) $parcel['fee']);
            $left -= $off;
            Shipment::create([
                'order_id' => $order->id,
                'seller_profile_id' => $parcel['vendor_id'],
                'status' => 'pending',
                'shipping_fee' => (int) $parcel['fee'] - $off,
                'shipping_cost' => (int) $parcel['fee'],
                'delivery_mode' => $parcel['mode'] ?? 'platform',
            ]);
        }
    }

    /**
     * الدفع عند الاستلام: كم يحصّل من الزبون من يسلّم كل طرد (المتجر نفسه أو شركة الشحن).
     * حصة الطرد = بنوده بعد الخصم + أجرة شحنه. ما زاد أو نقص على مستوى الطلب كله
     * (دين شحن سابق، نقاط، رصيد هدايا) يُحمَّل على أول طرد لشركة الشحن، وإلا على أول طرد.
     * يُعاد بعد إلغاء طرد: يوزَّع ما بقي على الطرود المفتوحة التي لم تُسلَّم (ما قُبض عند تسليم غيرها لا يُطلب ثانية).
     */
    public function assignCashToCollect(Order $order): void
    {
        $open = $order->shipments()->open()->orderBy('id')->get();
        $parcels = $open->where('status', '!=', 'delivered')->values();
        if ($parcels->isEmpty()) {
            return;
        }
        $items = $order->items()->get()->groupBy('vendor_id');
        $shares = $parcels->mapWithKeys(fn (Shipment $p) => [$p->id => $this->shareOf($p, $items->get($p->seller_profile_id, collect()))]);

        $collected = (int) $open->where('status', 'delivered')->sum('cod_amount');
        $extra = (int) $order->total - $collected - (int) $shares->sum();
        $carrier = $parcels->firstWhere('delivery_mode', 'platform') ?? $parcels->first();
        $ordered = $parcels->sortBy(fn (Shipment $p) => $p->id === $carrier->id ? 0 : 1)->values();

        foreach ($ordered as $parcel) {
            $amount = max(0, $shares[$parcel->id] + $extra);
            $extra = min(0, $shares[$parcel->id] + $extra); // ما بقي من خصم لم يتسع له هذا الطرد
            $parcel->update(['cod_amount' => $amount]);
        }
    }

    /** حصة الطرد من الطلب = بنود متجره بعد الخصم + أجرة شحنه. */
    private function shareOf(Shipment $parcel, Collection $items): int
    {
        return (int) $items->sum(fn ($i) => (int) $i->subtotal - (int) $i->discount_amount) + (int) $parcel->shipping_fee;
    }

    /**
     * يغيّر طرداً واحداً (البائع أو الإدارة) ثم يحسب حالة الطلب.
     *
     * @param  callable(Shipment, Order): void|null  $guard  قواعد إضافية تُفحص على الحالة المقفولة
     * @param  string|null  $note  يُضاف لإشعار الزبون (سبب الإلغاء مثلاً)
     *
     * @throws \DomainException
     */
    public function change(Shipment $parcel, string $to, ?callable $guard = null, ?string $note = null): Shipment
    {
        $result = DB::transaction(function () use ($parcel, $to, $guard) {
            $order = Order::whereKey($parcel->order_id)->lockForUpdate()->firstOrFail();
            $locked = Shipment::whereKey($parcel->id)->lockForUpdate()->firstOrFail();
            $from = $locked->status;

            if (in_array($from, Shipment::CLOSED, true) && $to !== $from) {
                throw new \DomainException('لا يمكن إعادة فتح طرد ملغى، فقد أُعيدت كمياته للمخزون.');
            }
            if ($guard) {
                $guard($locked, $order);
            }
            if ($from === $to) {
                return [$locked, false];
            }
            if ($to === 'cancelled') {
                // مرتجع مفتوح على طرد متجر آخر لا يمنع إلغاء هذا الطرد
                $this->assertNoOpenReturn($order, (int) $locked->seller_profile_id);
            }

            $this->move($order, $locked, $to, partial: true);
            $this->syncOrderStatus($order);

            return [$locked, true];
        });

        [$parcel, $changed] = $result;
        if ($changed) {
            $parcel->loadMissing('seller.shippingSetting', 'order');
            // جاهز للاستلام من المحل: يعرف الزبون أين يذهب
            $pickupAt = $parcel->delivery_mode === 'pickup' && in_array($to, ['shipped', 'in_transit'], true)
                ? $parcel->seller?->shippingSetting?->pickup_address : null;
            AppNotification::send($parcel->order->user_id, 'shipment_updated',
                'تحديث على طلبك #'.$parcel->order->order_number,
                'طرد '.($parcel->seller?->store_name ?? 'المتجر').': '.$parcel->statusLabel()
                    .($pickupAt ? ' - العنوان: '.$pickupAt : '')
                    .($parcel->tracking_number ? ' - رقم التتبع: '.$parcel->tracking_number : '')
                    .($note ? ' — '.$note : '')
                    .$this->refundNote($parcel, $to),
                route('customer.orders.show', $parcel->order_id));
        }

        return $parcel;
    }

    /** طرد أُلغي من طلب مدفوع: يعرف الزبون أن ثمنه عاد لرصيده، لا أنه ضاع. */
    private function refundNote(Shipment $parcel, string $to): string
    {
        if ($to !== 'cancelled' || (int) $parcel->refund_amount <= 0 || $parcel->order?->payment_status !== 'paid') {
            return '';
        }

        return ' — '.__('أُعيد لك :amount ل.س إلى رصيد الهدايا، تستخدمه في طلبك القادم.', [
            'amount' => number_format((int) $parcel->refund_amount / 100),
        ]);
    }

    /**
     * ينقل كل طرود الطلب المفتوحة إلى حالة الطلب الجديدة (تغيير الطلب كاملاً من الإدارة أو العميل).
     * يُستدعى من Order::changeStatus تحت قفل الطلب؛ آثار الطلب نفسه تبقى هناك.
     */
    public function cascade(Order $order, string $to): void
    {
        $status = $this->statusFromOrder($to);
        foreach ($this->ensureFor($order) as $parcel) {
            // طرد سبق الطلب (سُلّم وغيره ما زال يُشحن) لا يُسحب للخلف معه
            $behind = $status === 'cancelled' || (self::RANK[$parcel->status] ?? 0) < (self::RANK[$status] ?? 0);
            if ($parcel->isOpen() && $parcel->status !== $status && $behind) {
                $this->move($order, Shipment::whereKey($parcel->id)->lockForUpdate()->first(), $status, partial: false);
            }
        }
    }

    /** آثار الطرد نفسه. partial=false عند إلغاء الطلب كله: آثار المال تبقى لإلغاء الطلب كما كانت. */
    private function move(Order $order, Shipment $parcel, string $to, bool $partial): void
    {
        $from = $parcel->status;
        $parcel->fill(['status' => $to]);
        if (in_array($to, ['shipped', 'in_transit', 'delivered'], true) && ! $parcel->shipped_at) {
            $parcel->shipped_at = now();
        }
        if ($to === 'delivered' && ! $parcel->delivered_at) {
            $parcel->delivered_at = now();
        }
        // تسليم بلا رمز أو صورة (شركة الشحن عبر فريق المنصة): يُعرف من سجّله
        if ($to === 'delivered' && ! $parcel->delivery_proof) {
            $parcel->forceFill(['delivery_proof' => DeliveryProof::STAFF, 'delivered_by' => auth()->id()]);
        }
        if ($to === 'cancelled') {
            $parcel->cancelled_at = now();
        }
        $parcel->save();

        $items = $order->items()->where('vendor_id', $parcel->seller_profile_id)->get();

        if ($to === 'delivered' && $from !== 'delivered') {
            $items->each->settleCommission();
            $this->cash->settle($order, $parcel);
        }

        if ($to === 'cancelled' && $from !== 'cancelled') {
            $items->each->reverseSettlement();
            $this->cash->reverse($order, $parcel);
            $order->restock($items);
            $this->deals->releaseItems($items);

            // إلغاء جزء من الطلب وبقية الطرود ماضية: يُطرح ما يخصه من الطلب ويُعاد ما دُفع عنه
            $othersOpen = $order->shipments()->open()->whereKeyNot($parcel->id)->exists();
            if ($partial && $othersOpen) {
                $this->settlePartialCancel($order, $parcel, $items);
                // الدفع عند الاستلام: ما بقي يُوزَّع من جديد (خصم نقاط أو رصيد كان على الطرد الملغى لا يضيع)
                if ($order->payment_status !== 'paid' && $order->payments()->where('method', 'cash_on_delivery')->exists()) {
                    $this->assignCashToCollect($order);
                }
            }
        }
    }

    /**
     * قيمة الطرد = بنوده بعد خصم الكوبون + أجرة شحنه.
     * غير مدفوع: يُطرح من المبلغ المستحق أولاً، وما زاد (إن كان رصيد هدايا قد غطّاه) يعود للرصيد.
     * مدفوع: يعود لرصيد الهدايا بحد ما بقي مدفوعاً (بطاقة + رصيد هدايا لم يُعد بعد).
     * total = ما بقي من البطاقة (أو المستحق)، فلا يُطرح منه إلا ما أُخذ من البطاقة؛
     * ما يُعاد يُحسب من رصيد الهدايا أولاً (فيبقى refundableForOrder صحيحاً عند إلغاء الطلب كله).
     * طرد رفضه الزبون في طلب مدفوع: أجرة شحنه تبقى للمنصة (من البطاقة) ولا تُعاد.
     */
    private function settlePartialCancel(Order $order, Shipment $parcel, Collection $items): void
    {
        $value = $this->valueOf($parcel, $items);
        $paid = $order->payment_status === 'paid';
        $card = $paid ? (int) $order->total : 0;
        $gift = $this->gifts->refundableForOrder($order);

        $reduce = $paid ? 0 : min((int) $order->total, $value);
        $returned = min($value - $reduce, $card + $gift);
        $kept = $parcel->refused_at ? $this->refusalKeep($order, $parcel, partial: true) : 0;
        $credit = max(0, $returned - $kept);
        $fromCard = $credit - min($credit, $gift);

        $order->update([
            'subtotal' => max(0, (int) $order->subtotal - (int) $items->sum('subtotal')),
            'discount_amount' => max(0, (int) $order->discount_amount - (int) $items->sum('discount_amount')),
            'shipping_fee' => max(0, (int) $order->shipping_fee - (int) $parcel->shipping_fee),
            'total' => max(0, (int) $order->total - $reduce - $kept - $fromCard),
        ]);
        if ($credit > 0) {
            $this->gifts->creditForCancelledParcel($order, $credit, $parcel->id);
        }
        $parcel->update(['refund_amount' => $credit]);

        $this->restoreExcessPoints($order, $parcel);
        $this->releaseUnusedCoupon($order);
    }

    /** خصم النقاط صار أكبر مما بقي في الطلب: الفائض يعود نقاطاً لصاحبها، ويُنقص خصم الطلب بقدره. */
    private function restoreExcessPoints(Order $order, Shipment $parcel): void
    {
        $remaining = (int) $order->subtotal - (int) $order->discount_amount + (int) $order->shipping_fee + (int) $order->shipping_debt_charged;
        $excess = (int) $order->points_discount - max(0, $remaining);
        if ($excess <= 0 || (int) $order->points_redeemed <= 0) {
            return;
        }
        $points = intdiv((int) $order->points_redeemed * $excess, (int) $order->points_discount);
        app(LoyaltyLedger::class)->restorePartOfRedeemed($order, $points, 'parcel_points:'.$parcel->id);
        $order->update([
            'points_discount' => (int) $order->points_discount - $excess,
            'points_redeemed' => (int) $order->points_redeemed - $points,
        ]);
    }

    /** الطرد الملغى كان وحده ما يغطيه الكوبون (خصم بنود، شحن، هدية): يعود الكوبون لمحفظة الزبون. */
    private function releaseUnusedCoupon(Order $order): void
    {
        if (! $order->customer_coupon_id) {
            return;
        }
        $open = $order->shipments()->open()->get(['seller_profile_id', 'shipping_fee', 'shipping_cost']);
        $stillUsed = $open->contains(fn (Shipment $p) => (int) $p->shipping_fee < (int) $p->shipping_cost)
            || $order->items()->whereIn('vendor_id', $open->pluck('seller_profile_id'))
                ->where(fn ($q) => $q->where('discount_amount', '>', 0)->orWhere('is_gift', true))->exists();
        if (! $stillUsed) {
            app(CouponRedeemer::class)->reverse($order);
        }
    }

    /** قيمة الطرد في الطلب = بنوده بعد خصم الكوبون + أجرة شحنه. */
    private function valueOf(Shipment $parcel, Collection $items): int
    {
        return (int) $items->sum(fn ($i) => (int) $i->subtotal - (int) $i->discount_amount) + (int) $parcel->shipping_fee;
    }

    /**
     * رفض الزبون طرداً من طلب مدفوع: كم من أجرة شحنه تُقتطع مما دُفع بالبطاقة (تحت قفل الطلب، قبل الإلغاء).
     * ما لا تغطيه البطاقة يصير ديناً على الزبون (ShippingDebt). طلب غير مدفوع: صفر (الأجرة كلها دين).
     */
    public function refusalKeep(Order $order, Shipment $parcel, bool $partial): int
    {
        if ($order->payment_status !== 'paid') {
            return 0;
        }
        $fee = (int) max($parcel->shipping_cost, $parcel->shipping_fee);
        $card = (int) $order->total;
        if (! $partial) {
            return min($fee, $card);
        }
        $value = $this->valueOf($parcel, $order->items()->where('vendor_id', $parcel->seller_profile_id)->get());

        return max(0, min($fee, $card, $value));
    }

    /** حالة الطلب من طروده، ثم آثار الطلب إن تغيّرت (تحت قفل الطلب). */
    private function syncOrderStatus(Order $order): void
    {
        $open = $order->shipments()->open()->pluck('status');
        $from = $order->status;

        $to = match (true) {
            $open->isEmpty() => 'cancelled',
            $open->every(fn ($s) => $s === 'delivered') => 'delivered',
            $open->contains(fn ($s) => self::RANK[$s] >= 2) => 'shipped',
            $open->contains('processing') => 'processing',
            default => in_array($from, ['pending', 'paid'], true) ? $from : 'pending',
        };

        if ($to !== $from) {
            $order->update(['status' => $to]);
            $order->settleForStatusChange($from);
        }
    }

    /** هل وصلت بعض الطرود ولم تصل أخرى بعد؟ (للعرض: «شُحن جزئياً») */
    public static function isPartiallyShipped(Order $order): bool
    {
        $open = $order->shipments->filter->isOpen();

        return $open->count() > 1
            && $open->contains(fn ($p) => (self::RANK[$p->status] ?? 0) >= 2)
            && $open->contains(fn ($p) => (self::RANK[$p->status] ?? 0) < 2);
    }

    private function statusFromOrder(string $orderStatus): string
    {
        return match ($orderStatus) {
            'processing', 'shipped', 'delivered', 'cancelled' => $orderStatus,
            default => 'pending',
        };
    }

    private function assertNoOpenReturn(Order $order, ?int $sellerProfileId = null): void
    {
        $open = $order->returnRequests()
            ->when($sellerProfileId, fn ($q) => $q->where('seller_profile_id', $sellerProfileId))
            ->where(fn ($q) => $q->whereIn('status', ReturnRequest::OPEN)
                ->orWhere(fn ($disputable) => $disputable->where('status', 'rejected')->where('dispute_by', '>', now())))->exists();
        if ($open) {
            throw new \DomainException('لا يمكن إلغاء الطلب وعليه طلب إرجاع مفتوح.');
        }
    }
}
