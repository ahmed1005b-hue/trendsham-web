<?php

namespace App\Support;

use App\Models\Category;
use App\Models\Product;
use Illuminate\Database\Eloquent\Builder;

/**
 * بحث المنتجات الموحّد للموقع والتطبيق: نفس المطابقة ونفس الفلاتر ونفس الترتيب.
 */
class ProductSearch
{
    /** خيارات الترتيب المعروفة؛ «الأكثر صلة» للبحث بكلمة. */
    public const SORTS = ['relevance', 'newest', 'price_asc', 'price_desc', 'rating'];

    /**
     * @param  array{q?: ?string, category?: ?string, store?: mixed, in_stock?: mixed, min_rating?: mixed, on_sale?: mixed, min_price?: mixed, max_price?: mixed, sort?: ?string}  $input
     * @return Builder<Product>
     */
    public static function query(array $input): Builder
    {
        $term = trim((string) ($input['q'] ?? ''));

        $products = Product::publiclyVisible()
            ->with(['primaryImage', 'images', 'category', 'vendor', 'activeDailyDeal'])
            ->withCount('reviews')
            ->withAvg('reviews', 'rating');

        if ($term !== '') {
            self::matchTerm($products, $term);
        }

        $products->priceBetween($input['min_price'] ?? null, $input['max_price'] ?? null);

        // القسم الرئيسي يشمل أقسامه الفرعية، كصفحة القسم نفسها
        if (filled($input['category'] ?? null)) {
            $category = Category::where('slug', (string) $input['category'])->first();
            if ($category) {
                $products->inCategory($category);
            } else {
                $products->whereRaw('1 = 0');
            }
        }

        if (filled($input['store'] ?? null)) {
            $products->where('vendor_id', (int) $input['store']);
        }

        if (filter_var($input['in_stock'] ?? false, FILTER_VALIDATE_BOOLEAN)) {
            $products->where('stock_quantity', '>', 0);
        }

        if (filled($input['min_rating'] ?? null) && (float) $input['min_rating'] > 0) {
            $products->having('reviews_avg_rating', '>=', (float) $input['min_rating']);
        }

        if (filter_var($input['on_sale'] ?? false, FILTER_VALIDATE_BOOLEAN)) {
            $products->whereNotNull('compare_at_price')->whereColumn('compare_at_price', '>', 'price');
        }

        $sort = $input['sort'] ?? null;
        if ($sort === null || $sort === '' || $sort === 'relevance') {
            $sort = $term !== '' ? 'relevance' : null;
        }

        return $sort === 'relevance' ? self::orderByRelevance($products, $term) : $products->applySort($sort);
    }

    /** النص الكامل في الاسم والوصف، وجزء من الاسم أو الرابط أو رمز المنتج، واسم المتجر، واسم القسم. */
    private static function matchTerm(Builder $products, string $term): void
    {
        $like = '%'.self::escapeLike($term).'%';
        $words = array_slice(preg_split('/\s+/u', $term, -1, PREG_SPLIT_NO_EMPTY), 0, 3);

        $products->where(function (Builder $q) use ($term, $like, $words) {
            $q->whereFullText(['name', 'description'], $term)
                ->orWhere('name', 'like', $like)
                ->orWhere('slug', 'like', $like)
                ->orWhere('sku', 'like', $like)
                ->orWhereHas('vendor', fn ($v) => $v->where('store_name', 'like', $like))
                ->orWhereHas('category', fn ($c) => $c->where('name', 'like', $like));

            // كل كلمة من أول ثلاث كلمات تكفي لمطابقة الاسم
            foreach ($words as $word) {
                $q->orWhere('name', 'like', '%'.self::escapeLike($word).'%');
            }
        });
    }

    /** الأكثر صلة أولاً: الاسم مطابق تماماً، ثم يبدأ بالكلمة، ثم يحتويها، ثم الباقي — والأحدث عند التساوي. */
    private static function orderByRelevance(Builder $products, string $term): Builder
    {
        $escaped = self::escapeLike($term);

        return $products
            ->orderByRaw('CASE WHEN products.name = ? THEN 0 WHEN products.name LIKE ? THEN 1 WHEN products.name LIKE ? THEN 2 ELSE 3 END', [$term, $escaped.'%', '%'.$escaped.'%'])
            ->latest();
    }

    private static function escapeLike(string $value): string
    {
        return str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $value);
    }
}
