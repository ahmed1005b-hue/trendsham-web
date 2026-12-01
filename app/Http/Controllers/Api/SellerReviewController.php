<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Resources\SellerReviewResource;
use App\Models\OrderItem;
use App\Models\SellerProfile;
use App\Services\StoreRatingService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

class SellerReviewController extends Controller
{
    public function index(Request $request, SellerProfile $sellerProfile)
    {
        abort_unless($sellerProfile->isApproved(), 404);

        $reviews = $sellerProfile->sellerReviews()
            ->with(['user:id,first_name', 'orderItem:id,product_name'])
            ->latest()
            ->paginate(20);

        return response()->json([
            'data' => SellerReviewResource::collection($reviews->getCollection())->resolve($request),
            'meta' => [
                'current_page' => $reviews->currentPage(),
                'last_page' => $reviews->lastPage(),
                'total' => $reviews->total(),
                'average_rating' => $sellerProfile->sellerReviews()->avg('rating'),
                'reviews_count' => $reviews->total(),
                'rating_breakdown' => [
                    '5' => $sellerProfile->sellerReviews()->where('rating', 5)->count(),
                    '4' => $sellerProfile->sellerReviews()->where('rating', 4)->count(),
                    '3' => $sellerProfile->sellerReviews()->where('rating', 3)->count(),
                    '2' => $sellerProfile->sellerReviews()->where('rating', 2)->count(),
                    '1' => $sellerProfile->sellerReviews()->where('rating', 1)->count(),
                ],
            ],
        ]);
    }

    /** تقييم واحد لكل متجر في كل طلب (StoreRatingService، نفس نموذج صفحة الطلب في الموقع). */
    public function store(Request $request, OrderItem $orderItem, StoreRatingService $ratings): JsonResponse
    {
        // فقط مالك الطلب يستطيع تقييم البائع
        Gate::authorize('review', $orderItem);
        $validated = $request->validate([
            'rating' => ['required', 'integer', 'min:1', 'max:5'],
            'comment' => ['nullable', 'string', 'max:2000'],
        ]);

        try {
            $review = $ratings->rate($request->user(), $orderItem, (int) $validated['rating'], $validated['comment'] ?? null);
        } catch (\DomainException $e) {
            return response()->json(['message' => __($e->getMessage())], 422);
        }

        return response()->json([
            'data' => new SellerReviewResource($review->load('user')),
        ], 201);
    }
}
