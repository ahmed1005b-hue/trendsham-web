<?php

namespace App\Services;

use App\Models\Order;
use App\Models\OrderItem;
use App\Models\SellerReview;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * تقييم المتجر من الزبون (الموقع والتطبيق بنفس القواعد):
 *  - تقييم واحد لكل متجر في كل طلب، لا لكل بند (كان طلب بخمسة بنود = خمسة تقييمات).
 *  - بعد تسليم الطلب فقط.
 *  - تحت قفل الطلب: ضغطتان متتاليتان لا تُنشئان تقييمين ولا خطأ 500.
 */
class StoreRatingService
{
    public const ALREADY_RATED_MESSAGE = 'لقد قيّمت هذا المتجر على هذا الطلب بالفعل.';

    /** @throws \DomainException */
    public function rate(User $customer, OrderItem $orderItem, int $rating, ?string $comment): SellerReview
    {
        return DB::transaction(function () use ($customer, $orderItem, $rating, $comment): SellerReview {
            $order = Order::whereKey($orderItem->order_id)->lockForUpdate()->firstOrFail();
            if ($order->status !== 'delivered') {
                throw new \DomainException('يمكن التقييم بعد تسليم الطلب فقط.');
            }
            if (self::hasRated($customer, $order, (int) $orderItem->vendor_id)) {
                throw new \DomainException(self::ALREADY_RATED_MESSAGE);
            }

            return SellerReview::create([
                'vendor_id' => $orderItem->vendor_id,
                'user_id' => $customer->id,
                'order_item_id' => $orderItem->id,
                'rating' => $rating,
                'comment' => filled($comment) ? trim($comment) : null,
            ]);
        });
    }

    /** هل قيّم الزبون هذا المتجر على هذا الطلب؟ (أي بند من بنود المتجر في الطلب) */
    public static function hasRated(User $customer, Order $order, int $vendorId): bool
    {
        return self::existing($customer, $order, $vendorId) !== null;
    }

    /** تقييم الزبون لهذا المتجر على هذا الطلب، إن وُجد. */
    public static function existing(User $customer, Order $order, int $vendorId): ?SellerReview
    {
        return SellerReview::where('user_id', $customer->id)
            ->where('vendor_id', $vendorId)
            ->whereIn('order_item_id', OrderItem::where('order_id', $order->id)->where('vendor_id', $vendorId)->select('id'))
            ->first();
    }
}
