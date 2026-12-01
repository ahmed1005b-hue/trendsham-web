<?php

namespace App\Checkout;

use App\Coupons\CouponIssuer;
use App\Coupons\CouponSelector;
use App\GiftCards\GiftCardService;
use App\Loyalty\LoyaltyCheckout;
use App\Models\CartItem;
use App\Models\User;
use App\Shipping\ShippingChoice;
use App\Shipping\ShippingDebt;
use Illuminate\Support\Collection;

/**
 * ملخص صفحة الدفع (الموقع وGET /api/v1/checkout/summary): أجرة كل طريقة، الكوبون، النقاط، والإجمالي.
 * كل المبالغ بالقروش؛ التطبيق يحوّلها إلى ليرات عند الرد.
 */
class CheckoutSummary
{
    /**
     * سلة العميل كما تعرضها صفحة الدفع، مع مزامنة كوبونات المحفظة قبل اختيار الأفضل.
     *
     * @return Collection<int, CartItem>
     *
     * @throws CheckoutException سلة فارغة
     */
    public function cart(User $user): Collection
    {
        $items = $user->cartItems()->with('product.activeDailyDeal', 'product.vendor', 'variant')->get();
        if ($items->isEmpty()) {
            throw CheckoutException::cartEmpty();
        }
        app(CouponIssuer::class)->syncFor($user);

        return $items;
    }

    /**
     * الكوبون يُقيَّم على أجرة الطريقة المختارة، كما عند تأكيد الطلب (PlaceOrder).
     *
     * @param  Collection<int, CartItem>  $items
     * @param  int|string|null  $couponChoice  null = الأفضل تلقائياً، 'none' = بلا كوبون، رقم = كوبون محدد من المحفظة
     * @return array{
     *     subtotal: int, method: string, quotes: array<string, array{fee: int, parcels: list<array<string, mixed>>}>,
     *     base_shipping: int, base_shipping_by_method: array<string, int>, shipping: int, shipping_by_method: array<string, int>,
     *     parcels: list<array<string, mixed>>, options: list<array<string, mixed>>, chosen: ?array{coupon: mixed, result: mixed},
     *     auto: bool, dropped_reason: ?string, discount: int, debt: int, cod_blocked: bool, cod_blocked_message: ?string,
     *     total: int, loyalty: array<string, mixed>, gift_balance: int
     * }
     */
    public function build(User $user, Collection $items, ShippingChoice $shipping, int|string|null $couponChoice, int $usePoints = 0): array
    {
        $subtotal = (int) $items->sum(fn ($item) => $item->subtotal);
        $method = $shipping->method;
        $quotes = ['home' => $shipping->quote($items, 'home'), 'center' => $shipping->quote($items, 'center')];
        $baseShipping = $quotes[$method]['fee'];

        // السلة كما تراها خدمة الكوبونات: كل سطر فيه product و subtotal
        $selector = app(CouponSelector::class);
        $pick = $selector->best($user, $items->values(), $baseShipping);
        $chosen = null;
        $droppedReason = null;
        if ($couponChoice === null) {
            $chosen = $pick['chosen'] ? ['coupon' => $pick['chosen'], 'result' => $pick['result']] : null;
        } elseif ($couponChoice !== 'none' && ($id = (int) $couponChoice)) {
            $chosen = collect($pick['options'])->first(fn ($o) => $o['coupon']->id === $id && $o['result']->ok);
            if (! $chosen) {
                // لماذا سقط الكوبون المختار، حتى يعيد العميل الاختيار ولا يعلق
                $dropped = $selector->evaluate($user, $id, $items->values(), $baseShipping);
                $droppedReason = $dropped['result']->reason ?? 'الكوبون غير موجود في محفظتك';
            }
        }

        $discount = $chosen['result']->discount ?? 0;
        $shippingDiscount = $chosen['result']->shippingDiscount ?? 0;
        $shippingFee = max(0, $baseShipping - $shippingDiscount);
        $debt = (int) $user->shipping_debt;
        $codBlocked = ShippingDebt::codBlocked($user);

        return [
            'subtotal' => $subtotal,
            'method' => $method,
            'quotes' => $quotes,
            'base_shipping' => $baseShipping,
            'base_shipping_by_method' => array_map(fn ($q) => $q['fee'], $quotes),
            'shipping' => $shippingFee,
            'shipping_by_method' => array_map(fn ($q) => max(0, $q['fee'] - $shippingDiscount), $quotes),
            'parcels' => $quotes[$method]['parcels'],
            'options' => $pick['options'],
            'chosen' => $chosen,
            'auto' => $couponChoice === null && $chosen !== null,
            'dropped_reason' => $droppedReason,
            'discount' => $discount,
            'debt' => $debt,
            'cod_blocked' => $codBlocked,
            'cod_blocked_message' => $codBlocked ? ShippingDebt::codBlockedMessage($user) : null,
            'total' => $subtotal + $shippingFee - $discount + $debt,
            'loyalty' => app(LoyaltyCheckout::class)->summary($user, $subtotal, $discount, $usePoints),
            'gift_balance' => app(GiftCardService::class)->balance($user->id),
        ];
    }
}
