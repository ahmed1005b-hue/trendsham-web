<?php

namespace App\Http\Controllers\Customer;

use App\Checkout\CheckoutException;
use App\Checkout\CheckoutSummary;
use App\Checkout\PlaceOrder;
use App\Coupons\Models\CustomerCoupon;
use App\Http\Controllers\Controller;
use App\Loyalty\LoyaltyException;
use App\Models\ShippingCenter;
use App\Shipping\Governorates;
use App\Shipping\ShippingChoice;
use App\Shipping\ShippingQuote;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class CheckoutController extends Controller
{
    public function show(Request $request, CheckoutSummary $checkout)
    {
        $user = $request->user();
        try {
            $items = $checkout->cart($user);
        } catch (CheckoutException) {
            return redirect()->route('customer.cart.index')->with('error', 'سلتك فارغة، أضف منتجات أولاً قبل إتمام الشراء.');
        }

        // اختيارات الشحن: من الرابط عند تغييرها، وإلا ما حُفظ في الجلسة، وإلا محافظة العنوان الافتراضي
        $shipping = $this->shippingChoice($request);
        $summary = $checkout->build($user, $items, $shipping, $request->session()->get('checkout_coupon'));
        if ($summary['dropped_reason'] !== null) {
            // الكوبون المختار لم يعد صالحاً لهذه السلة: نرجع للأفضل ونخبر العميل
            $request->session()->forget('checkout_coupon');
            $summary = $checkout->build($user, $items, $shipping, null);
            $couponNotice = 'الكوبون الذي اخترته لم يعد صالحاً لهذه السلة، فاخترنا لك الأفضل المتاح.';
        }

        return view('customer.checkout.show', [
            'items' => $items,
            'subtotal' => $summary['subtotal'],
            'deliveryMethod' => $summary['method'],
            'shippingByMethod' => $summary['shipping_by_method'],
            'baseShippingByMethod' => $summary['base_shipping_by_method'],
            'shippingFee' => $summary['shipping'],
            'baseShippingFee' => $summary['base_shipping'],
            'parcels' => $summary['parcels'],
            'shippingChoice' => $shipping,
            'governorates' => Governorates::ALL,
            'centers' => ShippingCenter::groupedForSelect(),
            'shippingDebt' => $summary['debt'],
            'codBlocked' => $summary['cod_blocked'],
            'discount' => $summary['discount'],
            'chosenCoupon' => $summary['chosen'],
            'autoCoupon' => $summary['auto'],
            'couponOptions' => $summary['options'],
            'couponNotice' => $couponNotice ?? null,
            'loyalty' => $summary['loyalty'],
            'giftBalance' => $summary['gift_balance'],
        ]);
    }

    /**
     * اختيارات الشحن في صفحة إتمام الطلب. تُغيَّر عبر رابط الصفحة (GET) وتُحفظ في الجلسة
     * حتى تبقى بعد أخطاء التحقق. أول زيارة: المحافظة من العنوان الافتراضي إن أمكن.
     */
    private function shippingChoice(Request $request): ShippingChoice
    {
        $keys = ['delivery_method', 'shipping_governorate', 'pickup_stores'];
        if ($request->hasAny($keys)) {
            $input = $request->validate(['delivery_method' => ['nullable', 'string'], ...ShippingChoice::rules()]);
            $request->session()->put('checkout_shipping', [
                'delivery_method' => $input['delivery_method'] ?? 'home',
                'shipping_governorate' => $input['shipping_governorate'] ?? null,
                'pickup_stores' => $input['pickup_stores'] ?? [],
            ]);
        }
        $saved = $request->session()->get('checkout_shipping');
        if ($saved !== null) {
            return ShippingChoice::fromInput($saved);
        }
        $user = $request->user();
        $address = $user->addresses()->orderByDesc('is_default')->orderBy('id')->first();

        return ShippingChoice::fromInput([], trim(($address?->city ?? '').' '.($user->city ?? '').' '.($user->address ?? '')));
    }

    /** اختيار كوبون من المحفظة للطلب الحالي (أو "بدون كوبون"). يُعاد التحقق عند تأكيد الطلب. */
    public function chooseCoupon(Request $request)
    {
        $choice = (string) $request->validate(['choice' => ['required', 'regex:/^(none|\d{1,18})$/']])['choice'];

        if ($choice !== 'none') {
            $owned = CustomerCoupon::whereKey((int) $choice)->where('user_id', $request->user()->id)->exists();
            if (! $owned) {
                return back()->with('error', 'هذا الكوبون غير موجود في محفظتك.');
            }
            $choice = (int) $choice;
        }

        $request->session()->put('checkout_coupon', $choice);

        return back()->with('success', $choice === 'none' ? 'سيُكمل الطلب بدون كوبون.' : 'تم اختيار الكوبون.');
    }

    public function store(Request $request, PlaceOrder $placeOrder)
    {
        $validated = $request->validate([
            'shipping_name' => ['required', 'string', 'max:255'],
            'shipping_phone' => ['required', 'string', 'max:20'],
            'delivery_method' => ['nullable', 'in:'.implode(',', ShippingQuote::METHODS)],
            'pickup_center_id' => ['nullable', 'required_if:delivery_method,center', Rule::exists('shipping_centers', 'id')->where('is_active', true)],
            'shipping_address' => ['nullable', 'required_unless:delivery_method,center', 'string', 'max:1000'],
            'payment_method' => ['required', 'in:cash_on_delivery,card,sham_cash'],
            'cod_confirmed' => ['accepted_if:payment_method,cash_on_delivery'],   // تعهّد صريح بالدفع عند الاستلام
            'use_points' => ['nullable', 'integer', 'min:0'],   // نقاط الولاء كخصم
            'use_gift_balance' => ['nullable', 'boolean'],      // رصيد بطاقات الهدايا
            ...ShippingChoice::rules(),
        ], [
            'pickup_center_id.required_if' => __('اختر مركز الشحن الذي ستستلم منه الطلب.'),
            'payment_method.required' => __('اختر طريقة الدفع.'),
            'cod_confirmed.accepted_if' => __('أكّد أنك ستدفع المبلغ نقداً عند الاستلام، أو اختر الدفع بالبطاقة.'),
        ]);
        $validated['use_gift_balance'] = $request->boolean('use_gift_balance');

        try {
            // الكوبون المختار في الجلسة: غائب = الأفضل، 'none' = بلا كوبون، رقم = كوبون من المحفظة
            $order = $placeOrder->handle($request->user(), $validated, $request->session()->get('checkout_coupon'));
        } catch (LoyaltyException $e) {
            return back()->withErrors(['use_points' => $e->getMessage()])->withInput();
        } catch (CheckoutException $e) {
            return $this->failed($request, $e);
        }
        $request->session()->forget(['checkout_coupon', 'checkout_shipping']);

        return $validated['payment_method'] === 'card' && (int) $order->total > 0
            ? redirect()->route('customer.checkout.pay', $order)
            : redirect()->route('customer.orders.show', $order)->with('success', 'تم إنشاء طلبك بنجاح.');
    }

    /** سبب رفض الطلب ← تحويل ورسالة للعميل */
    private function failed(Request $request, CheckoutException $e): RedirectResponse
    {
        return match ($e->reason) {
            CheckoutException::CART_EMPTY => redirect()->route('customer.cart.index')->with('error', 'سلتك فارغة، أضف منتجات أولاً قبل إتمام الشراء.'),
            CheckoutException::PAYMENT_UNAVAILABLE => back()->withInput()->withErrors(['payment_method' => $e->getMessage()]),
            CheckoutException::ITEM_UNAVAILABLE, CheckoutException::PRICE_CHANGED => redirect()->route('customer.cart.index')->with('error', $e->getMessage()),
            CheckoutException::ALREADY_ORDERED => $e->existingOrder
                ? redirect()->route('customer.orders.show', $e->existingOrder)->with('success', $e->getMessage())
                : redirect()->route('customer.cart.index'),
            CheckoutException::COUPON_INVALID => $this->couponFailed($request, $e),
            default => back()->with('error', $e->getMessage()),
        };
    }

    /** الكوبون المختار سقط: نعود للاختيار التلقائي ليرى العميل المبلغ الجديد قبل التأكيد */
    private function couponFailed(Request $request, CheckoutException $e): RedirectResponse
    {
        $request->session()->forget('checkout_coupon');

        return back()->with('error', 'لم يُنفَّذ الطلب: الكوبون الذي اخترته لم يعد صالحاً ('.$e->couponReason.'). راجع المبلغ الجديد ثم أكّد الطلب.');
    }
}
