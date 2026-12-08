<?php

namespace App\Services;

use App\Models\PlatformSetting;
use App\Models\Product;
use App\Support\AppCache;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;

/**
 * السعر بالدولار: البائع يكتب السعر بالدولار، والزبون يرى دائماً سعراً بالليرة
 * محسوباً من سعر الدولار في إعدادات المنصة. كل حسابات السلة والدفع تبقى على عمود السعر بالليرة.
 */
class UsdPricing
{
    public const SYP = 'SYP';

    public const USD = 'USD';

    /** أعلى سعر بالدولار لمنتج واحد. */
    public const MAX_USD = 1000000;

    /** سعر الدولار الحالي بالليرة، أو null إذا لم يضعه المدير بعد. */
    public static function rate(): ?int
    {
        $rate = (int) PlatformSetting::current()->usd_rate;

        return $rate > 0 ? $rate : null;
    }

    /** هل يكتب البائع السعر في هذا الطلب بالدولار. */
    public static function isUsd(Request $request): bool
    {
        return strtoupper((string) $request->input('price_currency')) === self::USD;
    }

    /**
     * سنتات الدولار إلى الوحدة الصغرى لليرة (×100)، مقرّبة لأقرب 100 ل.س
     * (ولأقرب ليرة للأسعار الصغيرة تحت 1000 ل.س) حتى لا تظهر أسعار مثل 152,347 ل.س.
     */
    public static function toSyp(int $usdCents, int $rate): int
    {
        $minor = $usdCents * $rate;
        $step = $minor >= 100000 ? 10000 : 100;

        return max(100, (int) round($minor / $step) * $step);
    }

    /** خانة العملة: الدولار لا يُقبل قبل أن يضع المدير سعر الدولار. */
    public static function currencyRules(): array
    {
        return ['price_currency' => ['nullable', 'in:SYP,USD', function (string $attribute, mixed $value, Closure $fail): void {
            if (strtoupper((string) $value) === self::USD && self::rate() === null) {
                $fail(__('التسعير بالدولار غير متاح الآن، اكتب السعر بالليرة.'));
            }
        }]];
    }

    /**
     * أعمدة السعر للحفظ من مدخلات البائع (السعر والسعر قبل الخصم بعملة الطلب).
     *
     * @param  array<string, mixed>  $validated
     * @return array{price: int, compare_at_price: int|null, usd_price: int|null, usd_compare_at_price: int|null}
     */
    public static function attributes(array $validated, Request $request): array
    {
        $compare = $validated['compare_at_price'] ?? null;
        $hasCompare = $compare !== null && $compare !== '' && (float) $compare > 0;

        if (! self::isUsd($request)) {
            return [
                'price' => (int) round($validated['price'] * 100),
                'compare_at_price' => $hasCompare ? (int) round($compare * 100) : null,
                'usd_price' => null,
                'usd_compare_at_price' => null,
            ];
        }

        $usd = (int) round($validated['price'] * 100);
        $usdCompare = $hasCompare ? (int) round($compare * 100) : null;

        return ['usd_price' => $usd, 'usd_compare_at_price' => $usdCompare, ...self::converted($usd, $usdCompare, (int) self::rate())];
    }

    /**
     * @return array{price: int, compare_at_price: int|null}
     */
    private static function converted(int $usd, ?int $usdCompare, int $rate): array
    {
        $price = self::toSyp($usd, $rate);
        $compare = $usdCompare !== null ? self::toSyp($usdCompare, $rate) : null;

        // التقريب قد يساوي السعرين: لا نعرض «خصماً» بلا فرق
        return ['price' => $price, 'compare_at_price' => $compare !== null && $compare > $price ? $compare : null];
    }

    /**
     * إعادة حساب أسعار كل المنتجات المسعّرة بالدولار بعد تغيير سعره.
     * التحديث مباشر على الجدول: تغيّر سعر الدولار لا يرسل تنبيهات «نزل السعر» لكل المنتجات معاً.
     *
     * @return int عدد المنتجات التي تغيّر سعرها
     */
    public static function repriceAll(int $rate): int
    {
        $changed = 0;
        Product::withTrashed()->whereNotNull('usd_price')
            ->select(['id', 'price', 'compare_at_price', 'usd_price', 'usd_compare_at_price'])
            ->chunkById(500, function ($products) use ($rate, &$changed): void {
                foreach ($products as $product) {
                    $prices = self::converted((int) $product->usd_price, $product->usd_compare_at_price !== null ? (int) $product->usd_compare_at_price : null, $rate);
                    if ($prices['price'] === (int) $product->price && $prices['compare_at_price'] === ($product->compare_at_price !== null ? (int) $product->compare_at_price : null)) {
                        continue;
                    }
                    Product::withTrashed()->whereKey($product->id)->toBase()->update([...$prices, 'updated_at' => now()]);
                    $changed++;
                }
            });

        if ($changed > 0) {
            Cache::forget(AppCache::HOME_WEB);
            Cache::forget(AppCache::HOME_PRODUCTS);
        }

        return $changed;
    }
}
