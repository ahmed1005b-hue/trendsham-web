<?php

namespace App\Services;

use App\Models\Order;
use App\Models\SellerProfile;
use App\Models\Shipment;
use App\Shipping\DeliveryProof;
use App\Shipping\ParcelService;
use App\Shipping\ShippingDebt;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Collection;

/**
 * ما يستطيع البائع فعله بطلبات منتجاته (الموقع والتطبيق — نفس القواعد).
 *  - يرى فقط الطلبات التي فيها منتجاته، وطلب البطاقة بعد تأكيد دفعه فقط.
 *  - يغيّر الحالة للأمام فقط: قيد التجهيز ← تم الشحن ← تم التسليم.
 *  - يلغي فقط قبل الشحن، ويكتب السبب ليصل للزبون. لا يضع "مدفوع" (يحدده الدفع/الإدارة).
 *  - «تم التسليم» فقط لطرد يسلّمه بنفسه؛ طرد شركة الشحن يسجّل تسليمه فريق المنصة
 *    (تسليمه يجعل طلب الدفع عند الاستلام مدفوعاً، أي أن المندوب قبض المال).
 *  - كل بائع يدير طرده فقط داخل الطلب المشترك مع متاجر أخرى.
 */
class SellerOrderService
{
    public const ALLOWED = ['processing', 'shipped', 'delivered', 'cancelled'];

    public const PLATFORM_DELIVERS = 'طرد شركة الشحن يسجّل تسليمه فريق المنصة بعد تأكيد المندوب.';

    public const REASON_REQUIRED = 'اكتب سبب الإلغاء حتى يعرفه الزبون.';

    public const REFUSAL_BY_PLATFORM = 'رفض استلام طرد شركة الشحن يسجّله فريق المنصة.';

    public const REFUSAL_NOT_SHIPPED = 'يُسجَّل الرفض لطرد خرج للزبون أو صار جاهزاً للاستلام فقط.';

    private const RANK = ParcelService::RANK;

    public function query(SellerProfile $vendor): Builder
    {
        return Order::releasedToSellers()->whereHas('items', fn ($q) => $q->where('vendor_id', $vendor->id));
    }

    public function owns(SellerProfile $vendor, Order $order): bool
    {
        return $order->items()->where('vendor_id', $vendor->id)->exists() && ! $order->isAwaitingOnlinePayment();
    }

    /** طرد البائع في هذا الطلب (جزء الطلب الخاص بمتجره). */
    public function parcelFor(SellerProfile $vendor, Order $order): Shipment
    {
        return app(ParcelService::class)->ensureFor($order)->get($vendor->id)
            ?? abort(403);
    }

    /** الحالات التي يستطيع البائع نقل طرده إليها الآن (لعرضها في القائمة). */
    public function nextStatuses(Order $order, SellerProfile $vendor): array
    {
        $parcel = app(ParcelService::class)->ensureFor($order)->get($vendor->id);
        if (! $parcel) {
            return [];
        }

        return array_values(array_filter(self::ALLOWED, fn ($to) => $this->transitionAllowed($parcel, $to)));
    }

    private function transitionAllowed(Shipment $parcel, string $to): bool
    {
        $from = $parcel->status;

        return match (true) {
            ! isset(self::RANK[$from]) => false,                                   // ملغى أو غير معروف
            $to === 'delivered' && ! $parcel->isSellerDelivered() => false,        // تسليم شركة الشحن للمنصة
            $to === 'cancelled' => self::RANK[$from] <= self::RANK['processing'],  // قبل الشحن فقط
            default => self::RANK[$to] > self::RANK[$from],                        // للأمام فقط
        };
    }

    /**
     * يغيّر البائع حالة طرده فقط؛ حالة الطلب الكاملة تُحسب من كل الطرود.
     *
     * @throws \DomainException برسالة عربية تُعرض للبائع
     */
    public function updateStatus(SellerProfile $vendor, Order $order, string $to, ?string $trackingNumber = null, ?string $reason = null, ?string $deliveryCode = null, ?UploadedFile $deliveryPhoto = null): Order
    {
        abort_unless($this->owns($vendor, $order), 403);

        if (! in_array($to, self::ALLOWED, true)) {
            throw new \DomainException('لا يمكن للبائع وضع هذه الحالة.');
        }
        $reason = trim((string) $reason);
        if ($to === 'cancelled' && $reason === '') {
            throw new \DomainException(__(self::REASON_REQUIRED));
        }

        $parcel = $this->parcelFor($vendor, $order);
        if ($trackingNumber !== null && trim($trackingNumber) !== '') {
            $parcel->update(['tracking_number' => trim($trackingNumber)]);
        }

        // إثبات التسليم (رمز الزبون أو صورة الطرد) قبل أي تغيير
        $proof = [];
        if ($to === 'delivered' && $parcel->isSellerDelivered() && $this->transitionAllowed($parcel, $to)) {
            $proof = app(DeliveryProof::class)->collect($parcel, $vendor->user, $deliveryCode, $deliveryPhoto);
        }

        try {
            $this->changeParcel($parcel, $to, $reason, $proof);
        } catch (\Throwable $e) {
            app(DeliveryProof::class)->discard($proof);

            throw $e;
        }

        return $order->refresh();
    }

    /** @param  array<string, mixed>  $proof */
    private function changeParcel(Shipment $parcel, string $to, string $reason, array $proof): void
    {
        // الانتقال يُفحص على الحالة المقفولة: إن غيّرتها الإدارة لحظتها (مثلاً شحنت الطرد) يُرفض إلغاء البائع
        app(ParcelService::class)->change($parcel, $to, function (Shipment $locked, Order $lockedOrder) use ($to, $proof) {
            $from = $locked->status;
            if ($to === 'delivered' && ! $locked->isSellerDelivered() && isset(self::RANK[$from])) {
                throw new \DomainException(__(self::PLATFORM_DELIVERS));
            }
            if (! $this->transitionAllowed($locked, $to)) {
                throw new \DomainException(__('لا يمكن نقل الطلب من ":from" إلى ":to".', ['from' => __(Shipment::STATUS_LABELS[$from] ?? $from), 'to' => __(Shipment::STATUS_LABELS[$to] ?? $to)]));
            }
            // آخر طرد في طلب مدفوع: إلغاؤه يلغي الطلب كله، والمال يرده المدير
            if ($to === 'cancelled' && $lockedOrder->needsRefundBeforeCancel()
                && $lockedOrder->shipments()->open()->whereKeyNot($locked->id)->doesntExist()) {
                throw new \DomainException(__('هذا الطلب مدفوع، فإلغاؤه كاملاً يكون عن طريق فريق الدعم حتى يُرد المبلغ للزبون. تواصل مع الدعم.'));
            }
            if ($to === 'delivered' && $proof !== []) {
                $locked->forceFill($proof);
            }
        }, $to === 'cancelled' ? __('السبب: :reason', ['reason' => $reason]) : null);
    }

    /** هل يسجّل البائع على طرده «رفض الزبون الاستلام» أو «لم يحضر»؟ لطرد يوصله هو وخرج للزبون. */
    public function canRecordRefusal(Shipment $parcel): bool
    {
        return $parcel->isSellerDelivered() && ! $parcel->refused_at
            && in_array($parcel->status, ['shipped', 'in_transit'], true);
    }

    /**
     * الزبون رفض استلام طرد وصّله المتجر بنفسه، أو لم يحضر لاستلامه من المحل.
     * نفس أثر تسجيل الفريق: يُلغى الطرد وتعود كمياته، ودين شحن ومنع دفع عند الاستلام شهراً.
     *
     * @return int أجرة الشحن التي صارت ديناً على الزبون
     *
     * @throws \DomainException
     */
    public function recordRefusal(SellerProfile $vendor, Order $order): int
    {
        abort_unless($this->owns($vendor, $order), 403);
        $parcel = $this->parcelFor($vendor, $order);
        if (! $this->canRecordRefusal($parcel)) {
            throw new \DomainException(__($parcel->isSellerDelivered() ? self::REFUSAL_NOT_SHIPPED : self::REFUSAL_BY_PLATFORM));
        }

        return app(ShippingDebt::class)->recordRefusal($parcel);
    }

    /** رسالة نجاح تسجيل الرفض للبائع. */
    public static function refusalMessage(Shipment $parcel): string
    {
        return $parcel->delivery_mode === 'pickup'
            ? __('سُجّل أن الزبون لم يحضر لاستلام طردك، فأُلغي وعادت كمياته إلى مخزونك.')
            : __('سُجّل رفض الزبون استلام طردك، فأُلغي وعادت كمياته إلى مخزونك، وأُضيفت أجرة توصيله لمحفظتك.');
    }

    /**
     * مبالغ طرد البائع وحده، لا الطلب كله (لا يرى البائع مبالغ المتاجر الأخرى).
     * $vendorItems: بنود متجره محمّلة مسبقاً (للقوائم، بلا استعلام لكل صف).
     *
     * @return array{subtotal: int, discount: int, shipping_fee: int, total: int}
     */
    public function parcelTotals(Order $order, Shipment $parcel, ?Collection $vendorItems = null): array
    {
        $items = $vendorItems ?? $order->items()->where('vendor_id', $parcel->seller_profile_id)->get(['subtotal', 'discount_amount']);
        $subtotal = (int) $items->sum('subtotal');
        $discount = (int) $items->sum('discount_amount');
        $shipping = (int) $parcel->shipping_fee;

        return ['subtotal' => $subtotal, 'discount' => $discount, 'shipping_fee' => $shipping, 'total' => $subtotal - $discount + $shipping];
    }
}
