<?php

namespace App\Checkout;

use App\Models\CartItem;
use App\Models\Order;
use App\Services\DailyDealQuota;

/**
 * سبب رفض إتمام الطلب (مشترك بين الموقع والتطبيق). كل واجهة تحوّل السبب إلى ردّها:
 * الموقع تحويل + رسالة، والتطبيق JSON + رمز HTTP + code.
 */
class CheckoutException extends \RuntimeException
{
    public const CART_EMPTY = 'cart_empty';

    public const PAYMENT_UNAVAILABLE = 'payment_unavailable';

    public const ITEM_UNAVAILABLE = 'cart_item_unavailable';

    public const PRICE_CHANGED = 'price_changed';

    public const ALREADY_ORDERED = 'already_ordered';

    public const STOCK_CONFLICT = 'stock_conflict';

    public const DEAL_SOLD_OUT = DailyDealQuota::SOLD_OUT;

    public const COUPON_INVALID = 'coupon_invalid';

    /**
     * @param  ?int  $cartItemId  البند غير المتاح (cart_item_unavailable)
     * @param  ?Order  $existingOrder  آخر طلب للعميل (already_ordered)
     * @param  ?string  $couponReason  لماذا سقط الكوبون المختار (coupon_invalid)
     */
    public function __construct(
        public readonly string $reason,
        string $message = '',
        public readonly ?int $cartItemId = null,
        public readonly ?Order $existingOrder = null,
        public readonly ?string $couponReason = null,
    ) {
        parent::__construct($message);
    }

    public static function cartEmpty(): self
    {
        return new self(self::CART_EMPTY);
    }

    public static function paymentUnavailable(string $message): self
    {
        return new self(self::PAYMENT_UNAVAILABLE, $message);
    }

    public static function itemUnavailable(CartItem $item, string $reason): self
    {
        return new self(
            self::ITEM_UNAVAILABLE,
            __('لا يمكن إتمام الطلب بسبب ":product": :reason', ['product' => $item->product?->name, 'reason' => $reason]),
            cartItemId: $item->id,
        );
    }

    public static function priceChanged(): self
    {
        return new self(self::PRICE_CHANGED, __('تغيّر سعر بعض المنتجات في سلتك (انتهى عرض أو عدّل البائع السعر). راجع السلة ثم أكّد الطلب.'));
    }

    public static function alreadyOrdered(?Order $latest): self
    {
        return new self(self::ALREADY_ORDERED, __('تم إرسال طلبك مسبقاً، ولن يُكرَّر.'), existingOrder: $latest);
    }

    public static function stockConflict(): self
    {
        return new self(self::STOCK_CONFLICT, 'الكمية المتوفرة من أحد المنتجات لم تعد كافية، رجاءً حدّث السلة.');
    }

    public static function dealSoldOut(): self
    {
        return new self(self::DEAL_SOLD_OUT, __('الكمية المتبقية من «عرض اليوم» لأحد المنتجات أقل من الكمية في سلتك. قلّل الكمية أو احذف المنتج من السلة.'));
    }

    public static function couponInvalid(string $couponReason): self
    {
        return new self(self::COUPON_INVALID, couponReason: $couponReason);
    }
}
