<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Product;
use App\Services\SizeAdvisor;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * PUT /api/v1/profile/measurements {height_cm, weight_kg, gender?}
 * مع product_id اختيارياً: يرجع الاقتراح الجديد لتلك القطعة مباشرة.
 */
class SizeProfileController extends Controller
{
    public function update(Request $request, SizeAdvisor $advisor): JsonResponse
    {
        $validated = $request->validate(
            SizeAdvisor::measurementRules() + ['product_id' => ['nullable', 'integer']],
            SizeAdvisor::measurementMessages(),
        );
        $user = $request->user();
        $advisor->saveMeasurements($user, $validated);

        $product = isset($validated['product_id']) ? Product::find($validated['product_id']) : null;

        return response()->json([
            'message' => __('حفظنا طولك ووزنك. رح نقترح عليك مقاسك على كل قطعة لبس.'),
            'height_cm' => $user->height_cm,
            'weight_kg' => $user->weight_kg,
            'gender' => $user->gender,
            'size_advice' => $product?->isLive() ? $advisor->advise($product, $user) : null,
        ]);
    }
}
