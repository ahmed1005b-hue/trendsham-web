<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Resources\ProductResource;
use App\Models\Category;
use App\Models\Product;
use App\Models\SellerProfile;
use App\Support\ProductSearch;
use App\Support\SearchLog;
use Illuminate\Http\Request;

class SearchController extends Controller
{
    public function index(Request $request)
    {
        $products = ProductSearch::query($request->only(['q', 'category', 'store', 'in_stock', 'min_rating', 'on_sale', 'min_price', 'max_price', 'sort']));

        $page = $products->paginate(min(max((int) $request->get('per_page', 20), 1), 100));
        if ($page->currentPage() === 1) {
            SearchLog::record((string) $request->get('q', ''), $page->total());
        }

        return ProductResource::collection($page);
    }

    /**
     * اقتراحات فورية (autocomplete) أثناء كتابة المستخدم
     * يعيد: أسماء المنتجات المطابقة + الأقسام + المتاجر
     */
    public function suggestions(Request $request)
    {
        $query = trim((string) $request->get('q', ''));

        if (mb_strlen($query) < 2) {
            return response()->json([
                'products' => [],
                'categories' => [],
                'stores' => [],
            ]);
        }

        // أفضل 5 منتجات مطابقة (بالاسم أولاً)
        $products = Product::publiclyVisible()
            ->with('primaryImage')
            ->where('name', 'like', "%{$query}%")
            ->orderByDesc('created_at')
            ->limit(5)
            ->get(['id', 'slug', 'name', 'price']);

        // الأقسام المطابقة
        $categories = Category::query()
            ->where('is_active', true)
            ->where('name', 'like', "%{$query}%")
            ->limit(3)
            ->get(['id', 'slug', 'name']);

        // المتاجر المطابقة
        $stores = SellerProfile::query()
            ->where('status', 'approved')
            ->where('store_name', 'like', "%{$query}%")
            ->limit(3)
            ->get(['id', 'store_name']);

        return response()->json([
            'products' => $products->map(fn ($p) => [
                'slug' => $p->slug,
                'name' => $p->name,
                'price' => $p->price / 100,
                'image' => $p->primaryImage ? asset('storage/'.$p->primaryImage->path) : null,
            ]),
            'categories' => $categories->map(fn ($c) => [
                'slug' => $c->slug,
                'name' => $c->name,
            ]),
            'stores' => $stores->map(fn ($s) => [
                'id' => $s->id,
                'name' => $s->store_name,
            ]),
        ]);
    }

    /**
     * الكلمات الأكثر رواجاً وبحثاً في المتجر
     */
    public function trending()
    {
        return response()->json([
            'trending' => [
                'عطور',
                'إلكترونيات',
                'أزياء نسائية',
                'أزياء رجالية',
                'ساعات',
                'حقائب',
                'أحذية',
                'المنزل والمطبخ',
                'تنزيلات',
            ],
        ]);
    }
}
