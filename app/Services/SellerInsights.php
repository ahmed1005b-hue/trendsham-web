<?php

namespace App\Services;

use App\Models\CartItem;
use App\Models\Favorite;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Product;
use App\Models\SellerProfile;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * «فرص البيع» للبائع (الموقع والتطبيق):
 * شو عم يدوّروا الزبائن، أي منتج رح يخلص قريباً، ومين مهتم بمنتجاته وما اشترى.
 */
class SellerInsights
{
    public const SEARCH_DAYS = 30;

    public const SALES_DAYS = 30;

    /** يُنبَّه البائع إن كان المنتج سيخلص خلال هذه المدة. */
    public const RUNNING_OUT_DAYS = 21;

    public const LIMIT = 15;

    /**
     * @return array{popular: list<array{term:string, searches:int, mine:int}>, missing: list<array{term:string, searches:int}>}
     */
    public function searches(SellerProfile $seller): array
    {
        $since = now()->subDays(self::SEARCH_DAYS)->toDateString();

        $popular = DB::table('search_logs')->where('day', '>=', $since)
            ->groupBy('term')->selectRaw('term, SUM(searches) as total')
            ->orderByDesc('total')->orderBy('term')->limit(self::LIMIT)->get()
            ->map(fn ($row) => [
                'term' => $row->term,
                'searches' => (int) $row->total,
                'mine' => Product::where('vendor_id', $seller->id)->where('status', 'active')
                    ->where('name', 'like', '%'.addcslashes($row->term, '%_\\').'%')->count(),
            ])->values()->all();

        $missing = DB::table('search_logs')->where('day', '>=', $since)->where('empty_searches', '>', 0)
            ->groupBy('term')->selectRaw('term, SUM(empty_searches) as total')
            ->orderByDesc('total')->orderBy('term')->limit(self::LIMIT)->get()
            ->map(fn ($row) => ['term' => $row->term, 'searches' => (int) $row->total])
            ->values()->all();

        return ['popular' => $popular, 'missing' => $missing];
    }

    /**
     * المنتجات التي ستخلص قريباً حسب سرعة بيعها بآخر 30 يوم (الأقرب أولاً).
     *
     * @return list<array{id:int, name:string, slug:string, stock:int, sold:int, days_left:int}>
     */
    public function runningOut(SellerProfile $seller): array
    {
        $sold = OrderItem::query()
            ->where('vendor_id', $seller->id)
            ->where('is_gift', false)
            ->whereHas('order', fn ($q) => $q->countedAsSale()->where('created_at', '>=', now()->subDays(self::SALES_DAYS)))
            ->groupBy('product_id')
            ->selectRaw('product_id, SUM(quantity) as units')
            ->pluck('units', 'product_id');

        if ($sold->isEmpty()) {
            return [];
        }

        return Product::where('vendor_id', $seller->id)->where('status', 'active')
            ->whereIn('id', $sold->keys())
            ->get(['id', 'name', 'slug', 'stock_quantity'])
            ->map(function (Product $product) use ($sold) {
                $units = (int) $sold[$product->id];
                $perDay = $units / self::SALES_DAYS;
                $stock = max(0, (int) $product->stock_quantity);

                return [
                    'id' => $product->id,
                    'name' => $product->name,
                    'slug' => $product->slug,
                    'stock' => $stock,
                    'sold' => $units,
                    'days_left' => (int) floor($stock / $perDay),
                ];
            })
            ->filter(fn (array $row) => $row['days_left'] <= self::RUNNING_OUT_DAYS)
            ->sortBy([['days_left', 'asc'], ['sold', 'desc']])
            ->take(self::LIMIT)->values()->all();
    }

    /**
     * منتجات حطّها الزبائن بالمفضلة أو بالسلة وما اشتروها (الأكثر اهتماماً أولاً).
     *
     * @return list<array{id:int, name:string, slug:string, price:int, favorites:int, carts:int, people:int}>
     */
    public function interested(SellerProfile $seller): array
    {
        return Product::where('vendor_id', $seller->id)->publiclyVisible()
            ->where(fn ($q) => $q->whereIn('id', Favorite::select('product_id'))->orWhereIn('id', CartItem::select('product_id')))
            ->get(['id', 'name', 'slug', 'price'])
            ->map(function (Product $product) {
                $favorites = $this->favoriteUserIds($product);
                $carts = $this->cartUserIds($product);

                return [
                    'id' => $product->id,
                    'name' => $product->name,
                    'slug' => $product->slug,
                    'price' => (int) $product->price,
                    'favorites' => $favorites->count(),
                    'carts' => $carts->count(),
                    'people' => $favorites->merge($carts)->unique()->count(),
                ];
            })
            ->filter(fn (array $row) => $row['people'] > 0)
            ->sortBy([['people', 'desc'], ['id', 'desc']])
            ->take(self::LIMIT)->values()->all();
    }

    /** الزبائن المهتمون بالمنتج ولم يشتروه: هم من يصلهم خصم «المهتمين». */
    public function interestedUserIds(Product $product): Collection
    {
        return $this->favoriteUserIds($product)->merge($this->cartUserIds($product))->unique()->values();
    }

    private function favoriteUserIds(Product $product): Collection
    {
        return Favorite::where('product_id', $product->id)
            ->whereHas('user', fn ($q) => $q->where('role', 'customer')->where('status', 'active'))
            ->whereNotIn('user_id', $this->buyers($product))
            ->pluck('user_id');
    }

    private function cartUserIds(Product $product): Collection
    {
        return CartItem::where('product_id', $product->id)
            ->whereHas('user', fn ($q) => $q->where('role', 'customer')->where('status', 'active'))
            ->whereNotIn('user_id', $this->buyers($product))
            ->distinct()->pluck('user_id');
    }

    private function buyers(Product $product)
    {
        return Order::query()->select('user_id')
            ->where('status', '!=', 'cancelled')
            ->whereHas('items', fn ($q) => $q->where('product_id', $product->id));
    }
}
