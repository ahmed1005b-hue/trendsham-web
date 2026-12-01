<?php

namespace App\Models;

use App\Services\StorefrontAttribution;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Collection;

class CartItem extends Model
{
    protected $fillable = ['user_id', 'product_id', 'variant_id', 'quantity', 'unit_price', 'original_unit_price', 'storefront_visit_id'];

    public function product()
    {
        return $this->belongsTo(Product::class);
    }

    public function variant()
    {
        return $this->belongsTo(ProductVariant::class, 'variant_id');
    }

    public function user()
    {
        return $this->belongsTo(User::class);
    }

    public function storefrontVisit()
    {
        return $this->belongsTo(StorefrontVisit::class);
    }

    /**
     * سعر الوحدة الآن وسعرها الأصلي: سعر «عرض اليوم» ما دام العرض قائماً، مع فرق اللون/المقاس.
     *
     * @return array{0: int, 1: int}
     */
    public static function currentPrices(Product $product, ?ProductVariant $variant): array
    {
        $deal = $product->relationLoaded('activeDailyDeal') ? $product->activeDailyDeal : $product->activeDailyDeal()->first();
        $adjustment = $variant ? (int) $variant->price_adjustment : 0;
        // العرض لا يرفع السعر أبداً
        $unitPrice = ($deal ? min((int) $product->price, (int) round($deal->discounted_price)) : (int) $product->price) + $adjustment;

        return [$unitPrice, (int) $product->price + $adjustment];
    }

    /**
     * يضيف الكمية إلى بند السلة أو ينشئه (نفس المنطق للموقع والتطبيق).
     * ضغطتان متزامنتان لا تنشئان سطرين: القيد الفريد يرفض الثاني فيُضاف إلى الأول.
     */
    public static function addToCart(int $userId, Product $product, ?ProductVariant $variant, int $quantity, int $stock, ?string $visitorToken): self
    {
        [$unitPrice, $originalUnitPrice] = self::currentPrices($product, $variant);

        $save = function () use ($userId, $product, $variant, $quantity, $stock, $visitorToken, $unitPrice, $originalUnitPrice): self {
            $item = self::firstOrNew([
                'user_id' => $userId,
                'product_id' => $product->id,
                'variant_id' => $variant?->id,
            ]);
            if (! $item->exists || ! $item->visitBelongsToSeller($product->vendor_id)) {
                $item->storefront_visit_id = app(StorefrontAttribution::class)
                    ->resolveVisit($visitorToken, $product->vendor_id)?->id;
            }
            $item->quantity = min($stock, ($item->exists ? $item->quantity : 0) + $quantity);
            $item->unit_price = $unitPrice;
            $item->original_unit_price = $originalUnitPrice;
            $item->save();

            return $item;
        };

        try {
            return $save();
        } catch (UniqueConstraintViolationException) {
            return $save();
        }
    }

    /** هل زيارة المتجر المحفوظة في البند تخص متجر هذا المنتج؟ */
    private function visitBelongsToSeller(int $sellerProfileId): bool
    {
        return $this->storefront_visit_id !== null
            && StorefrontVisit::query()
                ->whereKey($this->storefront_visit_id)
                ->where('seller_profile_id', $sellerProfileId)
                ->exists();
    }

    /** هل سعر الوحدة المحفوظ في السلة هو سعر المنتج الآن؟ */
    public function hasCurrentPrice(Product $product): bool
    {
        return $this->unit_price !== null
            && (int) $this->unit_price === self::currentPrices($product, $this->variant)[0];
    }

    /**
     * يحدّث أسعار البنود التي تغيّر سعرها منذ أُضيفت (انتهى العرض أو عدّل البائع السعر).
     * بند قديم بلا سعر محفوظ تعرضه السلة بسعره الحالي أصلاً، فيُملأ دون أن يُعدّ تغيّراً.
     *
     * @param  Collection<int, self>  $items
     * @return bool هل تغيّر سعر بند واحد على الأقل
     */
    public static function repriceStale(Collection $items): bool
    {
        $changed = false;
        foreach ($items as $item) {
            $hadPrice = $item->unit_price !== null;
            if ($hadPrice && $item->original_unit_price !== null && $item->hasCurrentPrice($item->product)) {
                continue;
            }
            $changed = $changed || ($hadPrice && ! $item->hasCurrentPrice($item->product));
            [$item->unit_price, $item->original_unit_price] = self::currentPrices($item->product, $item->variant);
            $item->save();
        }

        return $changed;
    }

    /**
     * سبب تعذّر شراء هذا البند الآن، أو null إن كان متاحاً: تعرضه السلة بجانب البند (الموقع والتطبيق)
     * ويرفض به إتمام الطلب. يُمرَّر المنتج المقفول عند التحقق داخل معاملة الطلب.
     */
    public function unavailableReason(?Product $product = null): ?string
    {
        $product ??= $this->product;
        if ($product === null || ! $product->isLive()) {
            return __('لم يعد هذا المنتج متاحاً للشراء.');
        }

        if ($this->variant_id !== null) {
            $variant = $this->variant;
            if ($variant === null || ! $variant->is_active || (int) $variant->product_id !== (int) $product->id) {
                return __('هذا اللون/المقاس لم يعد متاحاً.');
            }
            $stock = (int) $variant->stock_quantity;
        } else {
            // بند قديم بلا لون/مقاس، ثم أضاف البائع ألواناً/مقاسات: لا يُباع بلا اختيار
            $hasActiveVariants = $product->relationLoaded('variants')
                ? $product->variants->contains('is_active', true)
                : $product->variants()->where('is_active', true)->exists();
            if ($hasActiveVariants) {
                return __('اختر اللون/المقاس: احذف المنتج وأعد إضافته بعد الاختيار.');
            }
            $stock = (int) $product->stock_quantity;
        }

        if ($stock < 1 || (int) $this->quantity < 1) {
            return __('نفدت الكمية.');
        }
        if ($stock < (int) $this->quantity) {
            return __('المتوفر :stock فقط، خفّض الكمية.', ['stock' => $stock]);
        }

        return null;
    }

    public function getSubtotalAttribute(): int
    {
        $unitPrice = $this->unit_price ?? ($this->product ? $this->product->price : 0);

        return $unitPrice * $this->quantity;
    }
}
