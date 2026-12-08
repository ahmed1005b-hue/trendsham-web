<?php

namespace App\Services;

use App\Models\Product;
use Illuminate\Http\Request;

/**
 * تعديل منتج من فريق المنصة (لوحة الموظف في الموقع والتطبيق) بنفس القواعد:
 *  - قواعد السعر نفسها للبائع (Product::priceRules): أقل سعر 1 ل.س والسعر قبل الخصم لا يتجاوز الضعف.
 *  - السعر قبل الخصم لا يُمسح إن لم يُرسل حقله (التطبيق القديم لا يرسله).
 *  - الكمية: يُطبَّق ما غيّره الموظف فقط (stock_snapshot)، مع حركة مخزون، فلا يرجّع كمية بيعت أثناء فتح النموذج.
 */
class StaffProductEditor
{
    public function __construct(
        private readonly ProductVariantSync $variants,
        private readonly StaffActivityLog $activity,
    ) {}

    /** @return array<string, mixed> */
    public function validate(Request $request): array
    {
        return $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'description' => ['nullable', 'string'],
            'category_id' => ['required', 'exists:categories,id,deleted_at,NULL'],
            ...Product::priceRules($request),
            'stock_quantity' => ['required', 'integer', 'min:0'],
        ], Product::priceMessages());
    }

    /** @param  array<string, mixed>  $validated */
    public function update(Request $request, Product $product, array $validated): void
    {
        $attributes = [
            'name' => $validated['name'],
            'description' => $validated['description'] ?? null,
            'category_id' => $validated['category_id'],
            'price' => (int) round($validated['price'] * 100),
        ];
        if (array_key_exists('compare_at_price', $validated)) {
            $attributes['compare_at_price'] = $validated['compare_at_price'] !== null
                ? (int) round($validated['compare_at_price'] * 100)
                : null;
        } elseif ($product->compare_at_price !== null
            && ((int) $product->compare_at_price <= $attributes['price'] || (int) $product->compare_at_price > $attributes['price'] * Product::MAX_LIST_PRICE_MULTIPLIER)) {
            // السعر الجديد أبطل الخصم القديم: لا يبقى «خصم» وهمي
            $attributes['compare_at_price'] = null;
        }
        // الفريق يعدّل بالليرة: إذا غيّر سعر منتج مسعّر بالدولار يصير سعره ثابتاً بالليرة
        if ($product->usd_price !== null && ($attributes['price'] !== (int) $product->price
            || (array_key_exists('compare_at_price', $attributes) && $attributes['compare_at_price'] !== ($product->compare_at_price !== null ? (int) $product->compare_at_price : null)))) {
            $attributes['usd_price'] = null;
            $attributes['usd_compare_at_price'] = null;
        }
        $product->update($attributes);

        $this->variants->applyStockEdit(
            $product, (int) $validated['stock_quantity'], ProductVariantSync::snapshot($request)['product'], 'تعديل من فريق المنصة',
        );

        // منتج له ألوان/مقاسات: مخزونه = مجموعها (الكمية تُعدَّل لكل لون/مقاس من البائع)
        $this->variants->syncProductStock($product);
        $this->activity->product($request->user(), 'product.update', $product);
    }
}
