<?php

namespace App\Services;

use App\Models\OrderItem;
use App\Models\Product;
use App\Models\SellerProfile;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/**
 * منتجات صفحة المتجر العامة (الموقع والتطبيق): الفلاتر، والأكثر مبيعاً/الأحدث، ومنتجات مشابهة.
 */
class StorefrontProducts
{
    private const CARD_RELATIONS = ['primaryImage', 'images', 'category', 'vendor', 'activeDailyDeal'];

    /**
     * فلاتر صفحة المتجر بعد التحقق منها.
     *
     * @return array{price_min?: numeric, price_max?: numeric, rating_min?: numeric, in_stock?: bool, page?: int, per_page?: int}
     */
    public function validatedFilters(Request $request): array
    {
        $filters = $request->validate([
            'price_min' => ['nullable', 'numeric', 'min:0', 'max:100000000'],
            'price_max' => ['nullable', 'numeric', 'min:0', 'max:100000000'],
            'rating_min' => ['nullable', 'numeric', 'min:0', 'max:5'],
            'in_stock' => ['nullable', 'boolean'],
            'page' => ['nullable', 'integer', 'min:1'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:50'],
        ]);
        if (isset($filters['price_min'], $filters['price_max']) && $filters['price_min'] > $filters['price_max']) {
            throw ValidationException::withMessages(['price_min' => 'الحد الأدنى للسعر يجب ألا يتجاوز الحد الأعلى.']);
        }

        return $filters;
    }

    /**
     * منتجات المتجر الظاهرة بعد الفلاتر، الأحدث أولاً، مع «في مفضلتي» للزائر المسجل.
     *
     * @param  array{price_min?: numeric, price_max?: numeric, rating_min?: numeric, in_stock?: bool}  $filters
     * @return Builder<Product>
     */
    public function filtered(SellerProfile $store, array $filters, ?User $viewer): Builder
    {
        $query = Product::publiclyVisible()
            ->where('vendor_id', $store->id)
            ->with(self::CARD_RELATIONS)
            ->withCount('reviews')
            ->withAvg('reviews', 'rating');
        if ($viewer) {
            $query->withExists(['favorites as is_favorited' => fn ($favorites) => $favorites->where('user_id', $viewer->id)]);
        }
        if (isset($filters['price_min'])) {
            $query->where('price', '>=', (int) round($filters['price_min'] * 100));
        }
        if (isset($filters['price_max'])) {
            $query->where('price', '<=', (int) round($filters['price_max'] * 100));
        }
        if (isset($filters['rating_min']) && $filters['rating_min'] > 0) {
            $query->having('reviews_avg_rating', '>=', $filters['rating_min']);
        }
        if (! empty($filters['in_stock'])) {
            $query->where('stock_quantity', '>', 0);
        }

        return $query->latest();
    }

    /**
     * منتجات من نفس القسم وبسعر قريب (±30%) من أول منتج في الصفحة.
     *
     * @return Collection<int, Product>
     */
    public function similar(SellerProfile $store, ?Product $anchor): Collection
    {
        if (! $anchor || ! $anchor->category_id) {
            return new Collection;
        }

        return Product::publiclyVisible()
            ->where('vendor_id', $store->id)
            ->where('category_id', $anchor->category_id)
            ->whereKeyNot($anchor->id)
            ->whereBetween('price', [(int) floor($anchor->price * .7), (int) ceil($anchor->price * 1.3)])
            ->with(self::CARD_RELATIONS)
            ->withCount('reviews')
            ->withAvg('reviews', 'rating')
            ->latest()
            ->limit(8)
            ->get();
    }

    /**
     * الأكثر مبيعاً (أو الأحدث) من منتجات المتجر، ثمانية على الأكثر.
     *
     * @return Collection<int, Product>
     */
    public function featured(SellerProfile $store, bool $bestSelling): Collection
    {
        // المبيعات بنفس قاعدة التحليلات (OrderItem::countedAsSale)، وبنود هذا المتجر فقط
        $sales = OrderItem::query()->countedAsSale()->withReturnedUnits()
            ->where('order_items.vendor_id', $store->id)
            ->groupBy('order_items.product_id')
            ->selectRaw('order_items.product_id, SUM('.OrderItem::KEPT_QUANTITY_SQL.') as sold_quantity')
            ->toBase();

        $query = Product::publiclyVisible()
            ->where('products.vendor_id', $store->id)
            ->leftJoinSub($sales, 'sales', fn ($join) => $join->on('sales.product_id', '=', 'products.id'))
            ->select('products.*')
            ->selectRaw('COALESCE(sales.sold_quantity, 0) as sold_quantity')
            ->with(self::CARD_RELATIONS)
            ->withCount('reviews')
            ->withAvg('reviews', 'rating');

        if ($bestSelling) {
            $query->orderByDesc('sold_quantity');
        }

        return $query->latest('products.created_at')->limit(8)->get();
    }
}
