<?php

namespace App\Http\Controllers;

use App\Coupons\StoreCoupons;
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
        $filters = $this->storefrontProducts->validatedFilters($request);
        $products = $this->storefrontProducts->filtered($sellerProfile, $filters, $request->user())->paginate(24)->withQueryString();

        return response()->view('stores.show', [
            'store' => $sellerProfile,
            'products' => $products,
            'bestSelling' => $this->storefrontProducts->featured($sellerProfile, true),
            'recentArrivals' => $this->storefrontProducts->featured($sellerProfile, false),
            'businessHoursStatus' => $hoursStatus->forSchedule($sellerProfile->business_hours_schedule),
            'isFollowed' => $request->user()
                ? $sellerProfile->followers()->where('user_id', $request->user()->id)->exists()
                : false,
            'similarProducts' => $this->storefrontProducts->similar($sellerProfile, $products->getCollection()->first()),
            'stories' => $sellerProfile->stories()->with('vendor')->visible()->latest()->limit(8)->get(),
            'storeCoupons' => app(StoreCoupons::class)->forStore($sellerProfile, $request->user()),
        ])->cookie(
            'trendsham_store_visitor',
            $token,
            525600,
            '/',
            null,
            $request->isSecure(),
            true,
            false,
            'Lax'
        );
    }

    public function products(Request $request, SellerProfile $sellerProfile)
    {
        abort_unless($sellerProfile->isApproved(), 404);
        $filters = $this->storefrontProducts->validatedFilters($request);
        $query = $this->storefrontProducts->filtered($sellerProfile, $filters, $request->user());
        $products = $query->paginate(24)->withQueryString();

        return response()->json([
            'data' => ProductResource::collection($products->getCollection())->resolve($request),
            'meta' => [
                'current_page' => $products->currentPage(),
                'last_page' => $products->lastPage(),
                'total' => $products->total(),
            ],
        ])->header('Cache-Control', 'private, no-store');
    }
}
