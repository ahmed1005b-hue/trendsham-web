<?php

namespace App\Checkout;

use App\Coupons\CouponRedeemer;
use App\Coupons\GiftLine;
use App\GiftCards\GiftCardService;
use App\Loyalty\LoyaltyCheckout;
use App\Loyalty\LoyaltyException;
use App\Models\AppNotification;
use App\Models\CartItem;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Payment;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\ShippingCenter;
use App\Models\User;
use App\Notifications\Push\SellerOrderNotifier;
use App\Payments\ShamCash;
use App\Services\DailyDealQuota;
use App\Services\PaymentService;
use App\Shipping\ParcelService;
use App\Shipping\ShippingChoice;
use App\Shipping\ShippingDebt;
use App\Shipping\ShippingQuote;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * إنشاء الطلب من سلة العميل — التنفيذ الوحيد لدفع الموقع والتطبيق.
 * الخادم هو المرجع: السلة والأسعار والكوبون والشحن تُقرأ وتُقفل من جديد داخل المعاملة.
 * ترتيب الأقفال: سلة المشتري ← المنتجات ← الألوان (بترتيب المعرّف) ← عرض اليوم ← كوبون العميل ← الحملة.
 */
class PlaceOrder
{
    /**
     * @param  array{shipping_name: string, shipping_phone: string, shipping_address?: ?string, delivery_method?: ?string, pickup_center_id?: int|string|null, payment_method: string, use_points?: int|string|null, use_gift_balance?: bool, shipping_governorate?: ?string, pickup_stores?: ?array<int, int|string>}  $input  مدخلات تحقّقت منها الواجهة
     * @param  int|string|null  $couponChoice  null = الأفضل تلقائياً، 'none' = بلا كوبون، رقم = كوبون اختاره العميل
     *
     * @throws CheckoutException سبب رفض معروف تحوّله الواجهة إلى ردّها
     * @throws LoyaltyException نقاط لا يمكن استبدالها
     */
    public function handle(User $user, array $input, int|string|null $couponChoice): Order
    {
        $this->assertPaymentAllowed($user, $input['payment_method']);

        $deliveryMethod = ShippingQuote::method($input['delivery_method'] ?? null);
        if ($deliveryMethod === 'center') {
            $input['shipping_address'] = ShippingCenter::findOrFail($input['pickup_center_id'])->pickupAddress();
        }
        $shipping = ShippingChoice::fromInput($input, $deliveryMethod === 'home' ? $input['shipping_address'] : null);

        $items = $user->cartItems()->with(['product.activeDailyDeal', 'variant', 'storefrontVisit'])->get();
        if ($items->isEmpty()) {
            throw CheckoutException::cartEmpty();
        }

        // كل بند يجب أن يكون قابلاً للشراء الآن (كمية، لون/مقاس، منتج ظاهر): الرسالة تسمّي البند وسببه
        foreach ($items as $item) {
            if (($reason = $item->unavailableReason()) !== null) {
                throw CheckoutException::itemUnavailable($item, $reason);
            }
        }

        // السعر يُحسب الآن لا عند الإضافة للسلة: عرض انتهى أو سعر عدّله البائع يظهر للعميل قبل الدفع
        if (CartItem::repriceStale($items)) {
            throw CheckoutException::priceChanged();
        }

        try {
            return DB::transaction(fn () => $this->placeLocked($user, $items, $input, $couponChoice, $deliveryMethod, $shipping));
        } catch (\DomainException $e) {
            throw $this->translate($e, $user);
        }
    }

    /**
     * البطاقة فقط حين يكون الدفع الإلكتروني مفعّلاً وبلا طلبات بطاقة معلّقة كثيرة،
     * والدفع عند الاستلام ممنوع على من تراكمت عليه أجرة طلبات رفضها.
     *
     * @throws CheckoutException
     */
    private function assertPaymentAllowed(User $user, string $paymentMethod): void
    {
        if ($paymentMethod === 'card' && ! app(PaymentService::class)->onlineEnabled()) {
            throw CheckoutException::paymentUnavailable(__('الدفع بالبطاقة غير متاح حالياً. اختر الدفع عند الاستلام.'));
        }

        if ($paymentMethod === 'card' && Order::openCardOrdersCount($user->id) >= Order::MAX_OPEN_CARD_ORDERS) {
            throw CheckoutException::paymentUnavailable(__('لديك طلبات بالبطاقة لم تُدفع بعد. ادفعها أو ألغها أولاً.'));
        }

        if ($paymentMethod === ShamCash::METHOD && ! ShamCash::enabled()) {
            throw CheckoutException::paymentUnavailable(__(ShamCash::DISABLED_MESSAGE));
        }

        // طلبات البطاقة وشام كاش غير المدفوعة تحجز مخزون المتاجر: حدّ واحد لهما معاً
        if ($paymentMethod === ShamCash::METHOD && Order::openCardOrdersCount($user->id) >= Order::MAX_OPEN_CARD_ORDERS) {
            throw CheckoutException::paymentUnavailable(__('لديك طلبات لم تُدفع بعد. أكمل دفعها أو ألغها أولاً.'));
        }

        if ($paymentMethod === 'cash_on_delivery' && ShippingDebt::codBlocked($user)) {
            throw CheckoutException::paymentUnavailable(ShippingDebt::codBlockedMessage($user));
        }
    }

    /**
     * داخل المعاملة: الأقفال، إعادة الفحص، ثم إنشاء الطلب وكل آثاره بالترتيب.
     *
     * @param  Collection<int, CartItem>  $items
     * @param  array<string, mixed>  $input
     */
    private function placeLocked(User $user, Collection $items, array $input, int|string|null $couponChoice, string $deliveryMethod, ShippingChoice $shipping): Order
    {
        // نقفل سلة المشتري ونقرؤها من جديد قبل أي شيء: ضغطتان متزامنتان على «تأكيد الطلب»
        // لا تُنشئان طلبين — الثانية تنتظر الأولى، ثم تجد بنود السلة قد حُذفت فتتوقف.
        $lockedIds = $user->cartItems()->lockForUpdate()->pluck('id');
        if ($items->pluck('id')->diff($lockedIds)->isNotEmpty()) {
            throw new \DomainException('already_ordered');
        }

        // الأقفال بترتيب المعرّف لا بترتيب السلة: مشتريان بسلتين معكوستين لا يتعطلان (deadlock)
        Product::whereIn('id', $items->pluck('product_id'))->orderBy('id')->lockForUpdate()->get(['id']);
        ProductVariant::whereIn('id', $items->pluck('variant_id')->filter())->orderBy('id')->lockForUpdate()->get(['id']);
        $products = collect($items->pluck('product_id'))
            ->map(fn ($id) => Product::with('activeDailyDeal')->whereKey($id)->lockForUpdate()->first());

        // نقفل اللون/المقاس ونقرأ كميته من جديد: مشتريان متزامنان لا يأخذان آخر قطعة معاً
        foreach ($items as $item) {
            if ($item->variant_id) {
                $item->setRelation('variant', ProductVariant::whereKey($item->variant_id)->lockForUpdate()->first()
                    ?? throw new \DomainException('stock_conflict'));
            }
        }

        // كل بند يُفحص تحت القفل (ظاهر، كمية، سعر) قبل حجز أي كمية من «عرض اليوم»
        foreach ($items as $index => $item) {
            $product = $products[$index] ?? null;
            if ($product === null || $item->unavailableReason($product) !== null) {
                throw new \DomainException('stock_conflict');
            }
            if (! $item->hasCurrentPrice($product)) {
                throw new \DomainException('price_changed');
            }
        }

        // كمية «عرض اليوم» تُحجز تحت القفل: لا تُباع أكثر من الكمية المحددة
        $dealClaims = app(DailyDealQuota::class)->claim($items);

        $products = $products->keyBy('id');
        $lines = $items->map(function ($item) use ($products) {
            $product = $products[$item->product_id];

            return (object) [
                'item' => $item,
                'product' => $product,
                'variant' => $item->variant,
                'vendor_id' => $product->vendor_id,
                'product_id' => $product->id,
                'quantity' => $item->quantity,
                'subtotal' => $item->subtotal,
            ];
        });

        $subtotal = (int) $lines->sum('subtotal');

        // كوبون المحفظة: يُقفل ويُعاد فحصه هنا على السلة الفعلية وعلى أجرة الطريقة المختارة
        $redeemer = app(CouponRedeemer::class);
        $shippingQuote = $shipping->quote($items, $deliveryMethod);
        $shippingCost = $shippingQuote['fee'];
        [$coupon, $couponResult, $dropped] = $redeemer->resolve($user, $couponChoice, $lines, $shippingCost);
        if ($dropped && is_int($couponChoice)) {
            // كوبون اختاره العميل صراحةً ولم يعد صالحاً: لا ننفّذ الطلب بسعر لم يره
            throw new \DomainException('coupon:'.$dropped);
        }
        $discount = $couponResult?->discount ?? 0;
        $shippingFee = max(0, $shippingCost - ($couponResult?->shippingDiscount ?? 0));
        $funder = $coupon?->campaign->funder;
        $debt = app(ShippingDebt::class)->takeForNewOrder($user); // أجرة طلب رفضه سابقاً

        $order = Order::create([
            'order_number' => Order::generateOrderNumber(),
            'user_id' => $user->id,
            'customer_coupon_id' => $coupon?->id,
            'status' => 'pending',
            'subtotal' => $subtotal,
            'shipping_fee' => $shippingFee,
            'shipping_cost' => $shippingCost,
            'shipping_debt_charged' => $debt,
            'discount_amount' => $discount,
            'total' => $subtotal + $shippingFee - $discount + $debt,
            'shipping_name' => $input['shipping_name'],
            'shipping_phone' => $input['shipping_phone'],
            'shipping_address' => $input['shipping_address'],
            'shipping_governorate' => $shipping->governorate,
            'delivery_method' => $deliveryMethod,
            'pickup_center_id' => $deliveryMethod === 'center' ? $input['pickup_center_id'] : null,
        ]);

        if ($coupon) {
            $redeemer->record($coupon, $couponResult, $order);
        }

        // نقاط الولاء بعد الكوبون (المنصة تتحمّل خصمها؛ لا تُوزَّع على البنود ولا تمس أرباح البائع)
        app(LoyaltyCheckout::class)->apply($user, $order, $input['use_points'] ?? null);

        // رصيد بطاقات الهدايا يغطي ما تبقّى (مع الشحن). طلب مغطّى بالكامل يُعدّ مدفوعاً
        if ($input['use_gift_balance'] ?? false) {
            app(GiftCardService::class)->spendForOrder($user, $order);
        }
        $fullyPaid = (int) $order->total === 0;
        if ($fullyPaid) {
            $order->update(['payment_status' => 'paid']);
        }

        foreach ($lines as $key => $line) {
            $lineDiscount = $couponResult?->lineDiscounts[$key] ?? 0;
            $product = $line->product;
            $item = $line->item;
            OrderItem::create([
                'order_id' => $order->id,
                'product_id' => $product->id,
                'variant_id' => $line->variant?->id,
                'daily_deal_id' => $dealClaims[$item->id] ?? null,
                'vendor_id' => $product->vendor_id,
                'storefront_visit_id' => $item->storefront_visit_id
                    && $item->storefrontVisit?->seller_profile_id === $product->vendor_id
                        ? $item->storefront_visit_id
                        : null,
                'product_name' => $product->name,
                'variant_label' => $line->variant?->label,
                'unit_price' => $item->unit_price ?? $product->effective_price,
                'quantity' => $item->quantity,
                'subtotal' => $line->subtotal,
                'discount_amount' => $lineDiscount,
                'discount_funder' => $lineDiscount > 0 ? $funder : null, // من يتحمّل الخصم عند حساب الأرباح
            ]);

            if ($line->variant) {
                $line->variant->decrement('stock_quantity', $item->quantity);
            }
            $product->adjustStock(-$item->quantity, 'sale', "طلب رقم {$order->order_number}");
        }

        // كوبون هدية: بند مجاني من متجر البائع يُخصم من مخزونه
        if ($coupon && $couponResult?->giftProductId) {
            app(GiftLine::class)->add($order, $coupon->campaign);
        }

        Payment::create([
            'order_id' => $order->id,
            'method' => $input['payment_method'],
            'status' => $fullyPaid ? 'paid' : 'pending',
            'amount' => $order->total,
        ]);

        // طرد لكل متجر بأجرته (خصم الشحن من الكوبون يُوزَّع على الطرود)
        app(ParcelService::class)->createForCheckout($order, $shippingQuote['parcels'], $shippingCost - $shippingFee);
        if ($input['payment_method'] === 'cash_on_delivery' && ! $fullyPaid) {
            app(ParcelService::class)->assignCashToCollect($order);
        }
        $user->cartItems()->delete();

        AppNotification::send(
            $user->id,
            'order_created',
            "تم استلام طلبك #{$order->order_number}",
            'سنقوم بمراجعته وتجهيزه قريباً.',
            route('customer.orders.show', $order)
        );
        app(SellerOrderNotifier::class)->notify($order);

        return $order;
    }

    /**
     * بعد التراجع عن المعاملة: سبب داخلي ← CheckoutException. أي سبب غير معروف يُعاد كما هو.
     */
    private function translate(\DomainException $e, User $user): \Throwable
    {
        $reason = $e->getMessage();

        if ($reason === 'already_ordered') {
            return CheckoutException::alreadyOrdered(Order::where('user_id', $user->id)->latest('id')->first());
        }
        if ($reason === 'stock_conflict') {
            return CheckoutException::stockConflict();
        }
        if ($reason === 'price_changed') {
            // نحدّث أسعار السلة حتى يرى العميل السعر الجديد عند عودته إليها
            CartItem::repriceStale($user->cartItems()->with(['product.activeDailyDeal', 'variant'])->get());

            return CheckoutException::priceChanged();
        }
        if ($reason === DailyDealQuota::SOLD_OUT) {
            return CheckoutException::dealSoldOut();
        }
        if (str_starts_with($reason, 'coupon:')) {
            return CheckoutException::couponInvalid(substr($reason, 7));
        }

        return $e;
    }
}
