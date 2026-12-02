<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Resources\CategoryResource;
use App\Http\Resources\ProductResource;
use App\Models\Category;
use App\Models\Product;
use App\Support\AppCache;
use Illuminate\Http\Request;

class CategoryController extends Controller
{
    public function index()
    {
        return CategoryResource::collection(AppCache::categoryTree());
    }

    public function show(Request $request, Category $category)
    {
        $products = Product::query()
            ->inCategory($category)
            ->publiclyVisible()
            ->with(['primaryImage', 'images', 'category', 'vendor', 'activeDailyDeal'])
            ->priceBetween($request->get('min_price'), $request->get('max_price'))
            ->applySort($request->get('sort'))
            ->paginate(min(max((int) $request->get('per_page', 20), 1), 100));

        return ProductResource::collection($products)->additional([
            'category' => new CategoryResource($category),
        ]);
    }
}
