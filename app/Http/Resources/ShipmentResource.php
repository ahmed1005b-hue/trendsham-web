<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class ShipmentResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        if (! $this->resource) {
            return [];
        }

        $window = $this->expectedWindow();

        return [
            'id' => $this->id,
            'seller_profile_id' => $this->seller_profile_id,
            'seller_name' => $this->whenLoaded('seller', fn () => $this->seller?->store_name),
            'status' => $this->status,
            'status_label' => __($this->statusLabel()),
            'delivery_mode' => $this->delivery_mode ?? 'platform',
            // يستلمه الزبون من محل المتجر: العنوان
            'pickup_address' => $this->delivery_mode === 'pickup' ? $this->seller?->shippingSetting?->pickup_address : null,
            // موعد الوصول المتوقع (أو جاهزية الاستلام) للطرد الذي لم يُسلَّم بعد
            'expected_from' => $window['from'] ?? null,
            'expected_to' => $window['to'] ?? null,
            'expected_label' => $this->expectedLabel(),
            'shipping_fee' => (int) $this->shipping_fee / 100,
            'refund_amount' => (int) $this->refund_amount / 100,
            'refused' => $this->refused_at !== null,
            // العميل يلغي طرد متجر واحد ما دام «قيد المراجعة» وفي الطلب طرود أخرى مفتوحة
            'can_be_cancelled' => $this->status === 'pending',
            'tracking_number' => $this->tracking_number,
            'shipping_company' => $this->whenLoaded('shippingCompany', fn () => $this->shippingCompany?->name),
            // صفحة تتبع الطرد عند الشركة (إن وضع المدير رابطاً للشركة)
            'tracking_url' => $this->relationLoaded('shippingCompany') ? $this->trackingUrl() : null,
            'shipped_at' => $this->shipped_at,
            'delivered_at' => $this->delivered_at,
        ];
    }
}
