<?php

namespace App\Http\Controllers\Api;

use App\Coupons\StoreCoupons;
use App\Http\Controllers\Controller;
use App\Http\Resources\ProductResource;
use App\Models\SellerProfile;
use App\Services\BusinessHoursStatus;
use App\Services\StorefrontAttribution;
use App\Services\StorefrontProducts;
use Illuminate\Http\Request;

class PublicStoreController extends Controller
{
    public function __construct(
        private readonly StorefrontAttribution $attribution,
        private readonly StorefrontProducts $storefrontProducts,
    ) {}

    public function show(Request $request, SellerProfile $sellerProfile, BusinessHoursStatus $hoursStatus)
    {
        abort_unless($sellerProfile->isApproved(), 404);
        $token = $this->attribution->tokenFor($request);
        $this->attribution->recordVisit($sellerProfile, $token);
        $viewer = auth('sanctum')->user() ?? $request->user();

        $perPage = min(max($request->integer('per_page', 20), 1), 50);
        $validated = $this->storefrontProducts->validatedFilters($request);
        $products = $this->storefrontProducts->filtered($sellerProfile, $validated, $viewer)->paginate($perPage)->withQueryString();

        $bestSelling = $this->storefrontProducts->featured($sellerProfile, true);
        $recentArrivals = $this->storefrontProducts->featured($sellerProfile, false);

        return response()->json([
            'store' => [
                'id' => $sellerProfile->id,
                'store_name' => $sellerProfile->store_name,
                'store_description' => $sellerProfile->store_description,
                'store_logo' => $sellerProfile->store_logo
                    ? asset('storage/'.$sellerProfile->store_logo)
                    : null,
                'store_banner' => $sellerProfile->store_banner
                    ? asset('storage/'.$sellerProfile->store_banner)
                    : null,
                'products_count' => $products->total(),
                'seller_rating' => $sellerProfile->getSellerRatingAttribute(),
                'seller_reviews_count' => $sellerProfile->sellerReviews()->count(),
                'store_contact_phone' => $sellerProfile->store_contact_phone,
                'store_whatsapp' => $sellerProfile->store_whatsapp_url,
                'store_instagram' => $sellerProfile->store_instagram_url,
                'business_hours' => $sellerProfile->business_hours,
                'business_hours_schedule' => $sellerProfile->business_hours_schedule,
                'shipping_policy' => $sellerProfile->shipping_policy,
                'return_policy' => $sellerProfile->return_policy,
                'business_hours_status' => $hoursStatus->forSchedule($sellerProfile->business_hours_schedule),
                'is_followed' => $viewer
                    ? $sellerProfile->followers()->where('user_id', $viewer->id)->exists()
                    : false,
                'followers_count' => $sellerProfile->followers()->count(),
            ],
            'visit_token' => $token,
            // كوبونات المتجر القابلة للجمع وحالتها لهذا العميل
            'coupons' => app(StoreCoupons::class)->forStore($sellerProfile, $viewer)
                ->map(fn ($row) => StoreCoupons::toApi($row))->values(),
            'featured' => [
                'best_selling' => ProductResource::collection($bestSelling)->resolve($request),
                'recent_arrivals' => ProductResource::collection($recentArrivals)->resolve($request),
            ],
            'products' => [
                'data' => ProductResource::collection($products->getCollection())->resolve($request),
                'meta' => [
                    'current_page' => $products->currentPage(),
                    'last_page' => $products->lastPage(),
                    'per_page' => $products->perPage(),
                    'total' => $products->total(),
                ],
            ],
            'similar_products' => ProductResource::collection($this->storefrontProducts->similar($sellerProfile, $products->getCollection()->first()))->resolve($request),
            'stories' => $sellerProfile->stories()->visible()->latest()->limit(8)->get()->map(fn ($story) => [
                'id' => $story->id,
                'image' => asset('storage/'.$story->image),
                'caption' => $story->caption,
                'expires_at' => $story->expires_at,
            ]),
        ])->header('Cache-Control', 'private, no-store');
    }

    public function products(Request $request, SellerProfile $sellerProfile)
    {
        abort_unless($sellerProfile->isApproved(), 404);
        $validated = $this->storefrontProducts->validatedFilters($request);
        $viewer = auth('sanctum')->user() ?? $request->user();
        $products = $this->storefrontProducts->filtered($sellerProfile, $validated, $viewer)->paginate($validated['per_page'] ?? 20)->withQueryString();

        return response()->json([
            'data' => ProductResource::collection($products->getCollection())->resolve($request),
            'meta' => [
                'current_page' => $products->currentPage(),
                'last_page' => $products->lastPage(),
                'per_page' => $products->perPage(),
                'total' => $products->total(),
            ],
        ])->header('Cache-Control', 'private, no-store');
    }
}
