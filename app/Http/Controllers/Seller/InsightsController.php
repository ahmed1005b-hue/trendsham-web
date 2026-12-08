<?php

namespace App\Http\Controllers\Seller;

use App\Coupons\SellerTargetedCoupons;
use App\Http\Controllers\Controller;
use App\Models\Product;
use App\Services\SellerInsights;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

/** «فرص البيع»: شو عم يدوّروا الزبائن، شو رح يخلص، ومين مهتم بمنتجاتك. */
class InsightsController extends Controller
{
    public function index(Request $request, SellerInsights $insights): View
    {
        $seller = $request->user()->sellerProfile;

        return view('seller.insights', [
            'searches' => $insights->searches($seller),
            'runningOut' => $insights->runningOut($seller),
            'interested' => $insights->interested($seller),
            'percents' => [5, 10, 15, 20, 25, 30],
        ]);
    }

    public function sendDiscount(Request $request, Product $product, SellerTargetedCoupons $coupons): RedirectResponse
    {
        $seller = $request->user()->sellerProfile;
        abort_unless((int) $product->vendor_id === (int) $seller->id, 404);

        $data = $request->validate(SellerTargetedCoupons::interestedRules(), SellerTargetedCoupons::interestedMessages());

        try {
            $sent = $coupons->sendToInterested($seller, $product, (int) $data['percent'], (int) $data['days'], $request->user());
        } catch (\DomainException $e) {
            return back()->with('error', $e->getMessage());
        }

        return back()->with('success', __('وصل الخصم لـ :n زبون مهتم.', ['n' => $sent]));
    }
}
