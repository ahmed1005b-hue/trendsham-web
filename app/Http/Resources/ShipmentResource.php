<?php

namespace App\Http\Resources;

use App\Http\Controllers\Admin\ShipmentController;
use App\Services\StoreRatingService;
use App\Shipping\DeliveryProof;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class ShipmentResource extends JsonResource
{
    /** صفحة الطلب للمدير والموظف: الحالات التي يقبلها الخادم للطرد. */
    private bool $staffView = false;

    public function forStaff(bool $staffView = true): static
    {
        $this->staffView = $staffView;

        return $this;
    }

    public function toArray(Request $request): array
    {
        if (! $this->resource) {
            return [];
        }

        $window = $this->expectedWindow();
        $proof = app(DeliveryProof::class);
        $user = $request->user();
        $isOwner = $user && $this->relationLoaded('order') && $this->order && $this->order->user_id === $user->id;
        $canSeeProof = $isOwner || $this->staffView || ($user && $user->sellerProfile?->id === $this->seller_profile_id);
        // تقييم المتجر لصاحب الطلب بعد التسليم: مرة واحدة لكل متجر في الطلب (StoreRatingService)
        $isOwnerOfDelivered = $request->user() && $this->relationLoaded('order') && $this->order
            && $this->order->user_id === $request->user()->id && $this->order->status === 'delivered';
        $storeRating = $isOwnerOfDelivered
            ? StoreRatingService::existing($request->user(), $this->order, (int) $this->seller_profile_id)?->rating
            : null;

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
            // التطبيق يطابق الشركة بالرقم لا بالاسم
            'shipping_company_id' => $this->shipping_company_id,
            'shipping_company' => $this->whenLoaded('shippingCompany', fn () => $this->shippingCompany?->name),
            // صفحة تتبع الطرد عند الشركة (إن وضع المدير رابطاً للشركة)
            'tracking_url' => $this->relationLoaded('shippingCompany') ? $this->trackingUrl() : null,
            'shipped_at' => $this->shipped_at,
            'delivered_at' => $this->delivered_at,
            // رمز الاستلام: لصاحب الطلب وحده، يعطيه لمن يسلّمه الطرد
            'delivery_code' => $isOwner && $proof->showsCode($this->resource) ? $proof->codeFor($this->resource) : null,
            // كيف ثبت التسليم (رمز / صورة / فريق المنصة)، للزبون وبائع الطرد والإدارة
            'delivery_proof' => $canSeeProof ? $proof->summary($this->resource) : null,
            'can_rate_store' => $isOwnerOfDelivered && $storeRating === null,
            'store_rating' => $storeRating,
            // نفس قواعد ShipmentController::assertParcelAllowed (الطرد المُسلَّم والمغلق بلا حالات)
            'next_statuses' => $this->when($this->staffView, fn () => ShipmentController::nextParcelStatuses($this->resource, $this->order)),
        ];
    }
}
