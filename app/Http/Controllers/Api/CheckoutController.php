<?php

namespace App\Http\Controllers\Api;

use App\Checkout\CheckoutException;
use App\Checkout\CheckoutSummary;
use App\Checkout\PlaceOrder;
use App\Coupons\CouponPresenter;
use App\Http\Controllers\Controller;
use App\Http\Resources\OrderResource;
use App\Loyalty\LoyaltyException;
use App\Shipping\Governorates;
use App\Shipping\ShippingChoice;
use App\Shipping\ShippingQuote;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class CheckoutController extends Controller
{
    public function summary(Request $request, CheckoutSummary $checkout)
    {
        $user = $request->user();
        try {
            $items = $checkout->cart($user);
        } catch (CheckoutException) {
            return response()->json(['message' => 'السلة فارغة.'], 400);
        }

        // طريقة الاستلام (home افتراضياً): أجرة لكل طرد، والكوبون يُقيَّم على أجرة الطريقة المختارة
        // shipping_governorate: محافظة الزبون (أسعار المتاجر التي توصل بنفسها)، وإلا تُخمَّن من shipping_address.
        // pickup_stores[]: متاجر يستلم الزبون طردها من محلها.
        $request->validate(ShippingChoice::rules());
        $choice = ShippingChoice::fromInput($request->query(), $request->query('shipping_address') ?? $user->city);

        // customer_coupon_id: غائب = الأفضل، 0 = بلا كوبون، رقم = كوبون محدد من المحفظة
        $summary = $checkout->build($user, $items, $choice, $this->couponChoice($request), $request->integer('use_points'));
        $chosen = $summary['chosen'];

        return response()->json([
            'subtotal' => $summary['subtotal'] / 100,
            'delivery_method' => $summary['method'],
            'shipping_fee' => $summary['shipping'] / 100,
            'base_shipping_fee' => $summary['base_shipping'] / 100,
            'shipping_by_method' => array_map(fn ($fee) => $fee / 100, $summary['shipping_by_method']),
            'shipping_governorate' => $choice->governorate,
            'governorates' => Governorates::ALL,
            'parcels' => array_map(fn ($p) => [
                'vendor_id' => $p['vendor_id'], 'store_name' => $p['store_name'], 'weight_kg' => round($p['weight_grams'] / 1000, 2), 'heavy' => $p['heavy'], 'fee' => $p['fee'] / 100,
                'mode' => $p['mode'], 'mode_label' => ShippingQuote::modeLabel($p['mode']), 'eta_min_days' => $p['eta_min'], 'eta_max_days' => $p['eta_max'],
                'eta_label' => ShippingQuote::etaLabel($p), 'can_pickup' => $p['can_pickup'], 'pickup_address' => $p['pickup_address'],
            ], $summary['parcels']),
            'shipping_debt' => $summary['debt'] / 100,
            'cod_blocked' => $summary['cod_blocked'],
            'cod_blocked_message' => $summary['cod_blocked_message'],
            'discount' => $summary['discount'] / 100,
            'total' => $summary['total'] / 100,
            'coupon' => $chosen ? CouponPresenter::coupon($chosen['coupon'], $chosen['result']) : null,
            'coupon_auto' => $summary['auto'],
            'coupon_dropped_reason' => $summary['dropped_reason'],
            'coupon_options' => collect($summary['options'])->map(fn ($o) => CouponPresenter::coupon($o['coupon'], $o['result']))->values(),
            'loyalty' => $this->loyaltyInSyp($summary['loyalty']),
            'gift_balance' => $summary['gift_balance'] / 100,
            'currency' => 'SYP',
            'pricing_note' => 'نطبّق أفضل كوبون في محفظتك تلقائياً، ويُعاد التحقق منه عند تأكيد الطلب.',
        ]);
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
            // كوبون المحفظة: غائب = الأفضل تلقائياً، null/0 = بلا كوبون، رقم = كوبون اختاره العميل
            'customer_coupon_id' => ['nullable', 'integer'],
            'use_points' => ['nullable', 'integer', 'min:0'],   // نقاط الولاء كخصم
            'use_gift_balance' => ['nullable', 'boolean'],      // رصيد بطاقات الهدايا
            ...ShippingChoice::rules(),
        ], [
            'payment_method.required' => __('اختر طريقة الدفع.'),
            'cod_confirmed.accepted_if' => __('أكّد أنك ستدفع المبلغ نقداً عند الاستلام، أو اختر الدفع بالبطاقة.'),
        ]);
        $validated['use_gift_balance'] = $request->boolean('use_gift_balance');

        try {
            $order = $placeOrder->handle($request->user(), $validated, $this->couponChoice($request));
        } catch (LoyaltyException $e) {
            return response()->json(['message' => $e->getMessage(), 'errors' => ['use_points' => [$e->getMessage()]]], 422);
        } catch (CheckoutException $e) {
            return $this->failed($e);
        }

        return new OrderResource($order->load('items', 'payment', 'shipments'));
    }

    /** customer_coupon_id: غائب = null (الأفضل)، 0 = 'none' (بلا كوبون)، رقم = كوبون محدد */
    private function couponChoice(Request $request): int|string|null
    {
        return $request->has('customer_coupon_id') ? ($request->integer('customer_coupon_id') ?: 'none') : null;
    }

    /** سبب رفض الطلب ← JSON برمز HTTP و code يقرؤهما التطبيق */
    private function failed(CheckoutException $e): JsonResponse
    {
        return match ($e->reason) {
            CheckoutException::CART_EMPTY => response()->json(['message' => 'السلة فارغة.'], 400),
            CheckoutException::PAYMENT_UNAVAILABLE => response()->json(['message' => $e->getMessage(), 'errors' => ['payment_method' => [$e->getMessage()]]], 422),
            CheckoutException::ITEM_UNAVAILABLE => response()->json([
                'message' => $e->getMessage(),
                'code' => 'cart_item_unavailable',
                'cart_item_id' => $e->cartItemId,
            ], 422),
            CheckoutException::ALREADY_ORDERED => response()->json([
                'message' => $e->getMessage(),
                'code' => 'already_ordered',
                'order_id' => $e->existingOrder?->id,
            ], 409),
            CheckoutException::STOCK_CONFLICT => response()->json(['message' => $e->getMessage()], 422),
            CheckoutException::COUPON_INVALID => response()->json([
                'message' => __('لا يمكن استخدام هذا الكوبون: :reason', ['reason' => $e->couponReason]),
                'code' => 'coupon_invalid',
            ], 422),
            // price_changed و deal_sold_out: الرمز نفسه هو السبب
            default => response()->json(['message' => $e->getMessage(), 'code' => $e->reason], 422),
        };
    }

    /** ملخص النقاط لصفحة الدفع في التطبيق — قيمة النقطة بالليرة */
    private function loyaltyInSyp(array $loyalty): array
    {
        $loyalty['point_value'] = $loyalty['point_value'] / 100;
        $loyalty['spend_per_point'] = $loyalty['spend_per_point'] / 100;
        $loyalty['points_discount'] = $loyalty['points_discount'] / 100;

        return $loyalty;
    }
}
