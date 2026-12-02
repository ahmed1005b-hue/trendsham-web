<?php

namespace App\Http\Controllers\Api\Seller;

use App\Http\Controllers\Controller;
use App\Http\Resources\ProductImageResource;
use App\Models\Product;
use App\Services\PhotoStudio\PhotoStudio;
use DomainException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

/**
 * استوديو الصور للتطبيق:
 * GET    .../images/{imageId}/studio           معاينة كل الخلفيات
 * POST   .../images/{imageId}/studio {scene}   تطبيق خلفية
 * DELETE .../images/{imageId}/studio           رجوع للأصل
 */
class PhotoStudioController extends Controller
{
    public function show(Product $product, int $imageId, PhotoStudio $studio): JsonResponse
    {
        Gate::authorize('manage', $product);
        $image = $product->images()->findOrFail($imageId);

        if (! $studio->enabled()) {
            return response()->json(['message' => __('استوديو الصور غير متاح حالياً.')], 503);
        }

        try {
            $scenes = $studio->previews($image);
        } catch (DomainException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json([
            'scenes' => $scenes,
            'can_restore' => $image->original_path !== null,
        ]);
    }

    public function update(Request $request, Product $product, int $imageId, PhotoStudio $studio): JsonResponse
    {
        Gate::authorize('manage', $product);
        $image = $product->images()->findOrFail($imageId);

        if (! $studio->enabled()) {
            return response()->json(['message' => __('استوديو الصور غير متاح حالياً.')], 503);
        }

        $validated = $request->validate(['scene' => ['required', Rule::in(PhotoStudio::sceneKeys())]]);

        try {
            $studio->apply($image, $validated['scene']);
        } catch (DomainException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json(['image' => new ProductImageResource($image), 'message' => __('تم تحسين الصورة.')]);
    }

    public function destroy(Product $product, int $imageId, PhotoStudio $studio): JsonResponse
    {
        Gate::authorize('manage', $product);
        $image = $product->images()->findOrFail($imageId);

        try {
            $studio->restore($image);
        } catch (DomainException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json(['image' => new ProductImageResource($image), 'message' => __('رجعت الصورة الأصلية.')]);
    }
}
