<?php

namespace App\Http\Controllers;

use App\Models\SellerProfile;
use App\Support\AppCache;
use App\Support\ProductSearch;
use Illuminate\Http\Request;

class SearchController extends Controller
{
    public function index(Request $request)
    {
        $query = trim((string) $request->get('q', ''));
        // نفس بحث التطبيق: اسم المتجر والقسم ورمز المنتج، مع فلاتر القسم والمتجر والتوفر والتقييم والخصم
        $filters = $request->only(['q', 'category', 'store', 'in_stock', 'min_rating', 'on_sale', 'min_price', 'max_price', 'sort']);

        return view('search.index', [
            'query' => $query,
            'products' => ProductSearch::query($filters)->paginate(24)->withQueryString(),
            'sort' => $request->get('sort', $query !== '' ? 'relevance' : 'newest'),
            'minPrice' => $request->get('min_price'),
            'maxPrice' => $request->get('max_price'),
            'searchFilters' => [
                'category' => (string) $request->get('category', ''),
                'store' => $request->filled('store') ? SellerProfile::where('status', 'approved')->find((int) $request->get('store')) : null,
                'in_stock' => $request->boolean('in_stock'),
                'on_sale' => $request->boolean('on_sale'),
                'min_rating' => (string) $request->get('min_rating', ''),
                'categories' => AppCache::categoryTree(),
            ],
        ]);
    }
}
