<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Resources\UserResource;
use App\Services\UserProfileUpdater;
use Illuminate\Http\Request;

class ProfileController extends Controller
{
    public function __construct(private readonly UserProfileUpdater $profiles) {}

    public function show(Request $request)
    {
        return new UserResource($request->user());
    }

    public function update(Request $request)
    {
        return new UserResource($this->profiles->update($request, $request->user(), 'current_password'));
    }

    public function updatePassword(Request $request)
    {
        $this->profiles->changePassword($request, $request->user());

        // جلسة الموقع تنتهي وحدها (auth.session)، ورموز التطبيق الأخرى تُحذف ويبقى هذا الجهاز
        $request->user()->tokens()->where('id', '!=', $request->user()->currentAccessToken()->id)->delete();

        return response()->json(['message' => 'تم تغيير كلمة السر.']);
    }

    public function followedStores(Request $request)
    {
        $stores = $request->user()->followedStores()
            ->where('status', 'approved')
            ->withCount(['products' => fn ($query) => $query->publiclyVisible()])
            ->withCount('followers')
            ->withAvg('sellerReviews', 'rating')
            ->latest('store_followers.created_at')
            ->paginate(20);

        $data = $stores->getCollection()->map(fn ($store) => [
            'id' => $store->id,
            'store_name' => $store->store_name,
            'store_description' => $store->store_description,
            'store_logo' => $store->store_logo ? asset('storage/'.$store->store_logo) : null,
            'store_banner' => $store->store_banner ? asset('storage/'.$store->store_banner) : null,
            'products_count' => (int) ($store->products_count ?? 0),
            'followers_count' => (int) ($store->followers_count ?? 0),
            'seller_rating' => $store->seller_reviews_avg_rating !== null ? round((float) $store->seller_reviews_avg_rating, 1) : null,
            'is_followed' => true,
            'followed_at' => optional($store->pivot?->created_at)->toIso8601String(),
        ])->values();

        return response()->json([
            'data' => $data,
            'meta' => [
                'current_page' => $stores->currentPage(),
                'last_page' => $stores->lastPage(),
                'per_page' => $stores->perPage(),
                'total' => $stores->total(),
            ],
        ]);
    }
}
