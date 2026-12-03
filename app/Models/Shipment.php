<?php

namespace App\Models;

use App\Services\EmployeeWorkload;
use App\Shipping\ShippingQuote;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * «طرد متجر»: جزء الطلب الخاص بمتجر واحد، بحالته ورقم تتبعه وأجرة شحنه.
 * الطلب الذي فيه أكثر من متجر له طرد لكل متجر، وحالة الطلب تُحسب من حالات طروده.
 */
class Shipment extends Model
{
    public const STATUS_LABELS = [
        'pending' => 'قيد المراجعة',
        'processing' => 'قيد التجهيز',
        'shipped' => 'تم الشحن',
        'in_transit' => 'في الطريق',
        'delivered' => 'تم التسليم',
        'cancelled' => 'ملغي',
        'returned' => 'مرتجع',
    ];

    /** طرود انتهت دون تسليم: لا تدخل في حساب حالة الطلب */
    public const CLOSED = ['cancelled', 'returned'];

    /** «تم الشحن» لطرد يستلمه الزبون من محل المتجر */
    public const PICKUP_READY = 'جاهز للاستلام من المحل';

    /** رمز الاستلام للزبون وحده (ShipmentResource / صفحة طلبه)، لا يُسلسل مع الطرد. */
    protected $hidden = ['delivery_code'];

    protected $fillable = [
        'order_id',
        'seller_profile_id',
        'shipping_company_id',
        'tracking_number',
        'status',
        'shipping_fee',
        'shipping_cost',
        'refund_amount',
        'shipped_at',
        'delivered_at',
        'cancelled_at',
        'refused_at',
        'delivery_mode',
        'cod_amount',
        'cash_settled_at',
    ];

    protected function casts(): array
    {
        return [
            'shipped_at' => 'datetime',
            'delivered_at' => 'datetime',
            'cancelled_at' => 'datetime',
            'refused_at' => 'datetime',
            'cash_settled_at' => 'datetime',
            'cod_amount' => 'integer',
            'shipping_fee' => 'integer',
            'shipping_cost' => 'integer',
            'refund_amount' => 'integer',
        ];
    }

    public function order()
    {
        return $this->belongsTo(Order::class);
    }

    public function seller()
    {
        return $this->belongsTo(SellerProfile::class, 'seller_profile_id');
    }

    public function shippingCompany()
    {
        return $this->belongsTo(ShippingCompany::class)->withTrashed();
    }

    /** بنود الطلب التي تخص متجر هذا الطرد. */
    public function items(): HasMany
    {
        return $this->hasMany(OrderItem::class, 'order_id', 'order_id')
            ->where('order_items.vendor_id', $this->seller_profile_id);
    }

    public function scopeOpen(Builder $query): Builder
    {
        return $query->whereNotIn('status', self::CLOSED);
    }

    /**
     * طرود لم تُشحن بعد مضي مهلتها: ثلاثة أيام، أو مدة التجهيز التي كتبها المتجر إن كانت أطول.
     * (للفريق وتنبيه البائع وقائمته — نفس التعريف في كل مكان)
     */
    public function scopeLate(Builder $query): Builder
    {
        return $query->whereIn('shipments.status', ['pending', 'processing'])
            ->whereHas('order', fn (Builder $order) => $order->whereRaw(
                'orders.created_at <= DATE_SUB(?, INTERVAL GREATEST(?, COALESCE((SELECT store_shipping_settings.prep_days FROM store_shipping_settings WHERE store_shipping_settings.seller_profile_id = shipments.seller_profile_id), 0)) DAY)',
                [now()->toDateTimeString(), EmployeeWorkload::LATE_AFTER_DAYS],
            ));
    }

    /** بعد كم يوم من الطلب يُعدّ طرد المتجر متأخراً. */
    public static function lateAfterDays(?int $prepDays): int
    {
        return max(EmployeeWorkload::LATE_AFTER_DAYS, (int) $prepDays);
    }

    /**
     * موعد الوصول المتوقع للزبون (أو جاهزية الاستلام من المحل)، من تاريخ الطلب ومدة تجهيز المتجر.
     * للطرد المفتوح الذي لم يُسلَّم بعد فقط.
     *
     * @return array{from: Carbon, to: Carbon}|null
     */
    public function expectedWindow(): ?array
    {
        if (! $this->isOpen() || $this->status === 'delivered' || ! $this->order?->created_at) {
            return null;
        }
        [$min, $max] = ShippingQuote::etaDays((string) $this->delivery_mode, $this->seller?->shippingSetting);
        $placed = $this->order->created_at->copy()->startOfDay();

        return ['from' => $placed->copy()->addDays($min), 'to' => $placed->copy()->addDays($max)];
    }

    /** نص موعد الوصول للعرض: «متوقع بين 2 و4 ديسمبر» أو «متوقع جاهزاً للاستلام 2 ديسمبر». */
    public function expectedLabel(): ?string
    {
        $window = $this->expectedWindow();
        if (! $window) {
            return null;
        }
        $from = $window['from']->translatedFormat('j F');
        $to = $window['to']->translatedFormat('j F');
        if ($this->delivery_mode === 'pickup') {
            return __('جاهز للاستلام المتوقع: :date', ['date' => $to]);
        }

        return $from === $to
            ? __('الوصول المتوقع: :date', ['date' => $to])
            : __('الوصول المتوقع: بين :from و:to', ['from' => $from, 'to' => $to]);
    }

    /** رابط تتبع الطرد عند شركة الشحن (للطرد الذي تشحنه الشركة فقط). */
    public function trackingUrl(): ?string
    {
        if ($this->isSellerDelivered()) {
            return null;
        }

        return $this->shippingCompany?->trackingUrlFor($this->tracking_number);
    }

    public function isOpen(): bool
    {
        return ! in_array($this->status, self::CLOSED, true);
    }

    public function statusLabel(): string
    {
        return self::labelFor((string) $this->status, $this->delivery_mode);
    }

    /** اسم الحالة لطريقة التوصيل: الاستلام من المحل لا «يُشحن» بل يصبح جاهزاً للاستلام. */
    public static function labelFor(string $status, ?string $mode): string
    {
        if ($mode === 'pickup' && in_array($status, ['shipped', 'in_transit'], true)) {
            return self::PICKUP_READY;
        }

        return self::STATUS_LABELS[$status] ?? $status;
    }

    /** المتجر نفسه يسلّم هذا الطرد (توصيل خاص أو استلام من محله)، لا شركة الشحن. */
    public function isSellerDelivered(): bool
    {
        return in_array($this->delivery_mode, ['self', 'pickup'], true);
    }

    public function deliveryModeLabel(): string
    {
        return ShippingQuote::modeLabel((string) $this->delivery_mode);
    }
}
