<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Resources\CartItemResource;
use App\Loyalty\LoyaltyCalculator;
use App\Models\CartItem;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Services\StorefrontAttribution;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

class CartController extends Controller
{
    public function index(Request $request)
    {
        $items = $request->user()->cartItems()->with('product.primaryImage', 'product.images', 'product.vendor', 'product.activeDailyDeal', 'variant')->get();

        $total = (int) $items->sum(fn ($item) => $item->subtotal);
        $calc = app(LoyaltyCalculator::class);
        $enabled = $calc->settings()->enabled();

        return response()->json([
            'items' => CartItemResource::collection($items),
            'total' => $total / 100,
            'will_earn_points' => $enabled ? $calc->pointsFor($total) : 0,   // نقاط الولاء المتوقعة
            'points_hint' => $items->isEmpty() ? null : $calc->hintText($total),
            'points_spend_per_point' => $enabled ? $calc->settings()->spendPerPoint() / 100 : null,   // ليحسب التطبيق التلميح محلياً عند تغيير الكميات
            'currency' => 'SYP',
        ]);
    }

    public function store(Request $request)
    {
        $validated = $request->validate([
            'product_id' => ['required', 'exists:products,id,deleted_at,NULL'],
            'variant_id' => ['nullable', 'exists:product_variants,id'],
            'quantity' => ['nullable', 'integer', 'min:1'],
        ]);

        $product = Product::with('activeDailyDeal')->findOrFail($validated['product_id']);
        abort_unless($product->isLive(), 404);

        $variant = null;
        $hasActiveVariants = $product->variants()->where('is_active', true)->exists();
        if (! empty($validated['variant_id'])) {
            $variant = ProductVariant::where('id', $validated['variant_id'])
                ->where('product_id', $product->id)
                ->where('is_active', true)
                ->firstOrFail();
        } elseif ($hasActiveVariants) {
            return response()->json(['message' => 'يرجى اختيار اللون/المقاس قبل الإضافة إلى السلة.'], 422);
        }

        $quantity = $validated['quantity'] ?? 1;

        $stock = $variant ? $variant->stock_quantity : $product->stock_quantity;
        abort_unless($stock > 0, 422, 'هذا المتغير غير متوفر حالياً.');

        $item = CartItem::addToCart($request->user()->id, $product, $variant, $quantity, $stock, $request->header(StorefrontAttribution::TOKEN_HEADER));

        return new CartItemResource($item->load('product.primaryImage', 'product.images', 'product.vendor', 'product.activeDailyDeal', 'variant'));
    }

    public function update(Request $request, CartItem $cartItem)
    {
        Gate::authorize('manage', $cartItem);

        $validated = $request->validate(['quantity' => ['required', 'integer', 'min:1']]);

        $cartItem->loadMissing('product', 'variant');
        $stock = $cartItem->variant ? $cartItem->variant->stock_quantity : $cartItem->product->stock_quantity;
        // نفدت الكمية: لا نحفظ كمية صفر، يبقى البند معلَّماً «غير متاح» حتى يحذفه العميل
        if ($stock < 1) {
            return response()->json(['message' => __('نفدت كمية هذا المنتج، احذفه من السلة أو انتظر توفره.')], 422);
        }
        $cartItem->update(['quantity' => min($validated['quantity'], $stock)]);

        return new CartItemResource($cartItem->load('product.primaryImage', 'product.images', 'product.vendor', 'product.activeDailyDeal', 'variant'));
    }

    public function destroy(Request $request, CartItem $cartItem)
    {
        Gate::authorize('manage', $cartItem);

        $cartItem->delete();

        return response()->json(['message' => 'تم الحذف من السلة.']);
    }

    public function clearAll(Request $request)
    {
        $request->user()->cartItems()->delete();

        return response()->json(['message' => 'تم مسح السلة بالكامل.']);
    }
}
