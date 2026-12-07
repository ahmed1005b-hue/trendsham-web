<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Controllers\ImageSearchController as WebImageSearchController;
use App\Http\Resources\ProductResource;
use App\Services\ImageSearch\ImageSearch;
use DomainException;
use Illuminate\Http\Request;

/** البحث بالصورة في التطبيق: يرفع صورة القطعة ويرجع المنتجات التي تشبهها، الأشبه أولاً. */
class ImageSearchController extends Controller
{
    public function __invoke(Request $request, ImageSearch $search)
    {
        $photo = $request->validate(WebImageSearchController::rules(), WebImageSearchController::messages())['image'];

        try {
            $products = $search->similarTo($photo->getRealPath());
        } catch (DomainException $e) {
            return response()->json(['message' => __($e->getMessage())], 422);
        }

        return ProductResource::collection($products)->additional(['meta' => ['count' => $products->count()]]);
    }
}
