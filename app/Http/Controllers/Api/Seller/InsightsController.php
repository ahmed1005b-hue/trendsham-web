<?php

namespace App\Http\Controllers\Api\Seller;

use App\Coupons\SellerTargetedCoupons;
use App\Http\Controllers\Controller;
use App\Http\Controllers\Seller\ThankYouCardController;
use App\Models\Order;
use App\Models\Product;
use App\Services\Pdf\PdfService;
use App\Services\SellerInsights;
use App\Shipping\ThankYouCard;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Symfony\Component\HttpFoundation\Response;

/** «فرص البيع» وبطاقة الشكر للتطبيق: نفس منطق صفحات الموقع. */
class InsightsController extends Controller
{
    public function index(Request $request, SellerInsights $insights): JsonResponse
    {
        $seller = $request->user()->sellerProfile;

        return response()->json([
            'searches' => $insights->searches($seller),
            'running_out' => $insights->runningOut($seller),
            'interested' => array_map(fn (array $row) => ['price' => $row['price'] / 100] + $row, $insights->interested($seller)),
            'percents' => [5, 10, 15, 20, 25, 30],
            'days' => [1, 3, 7],
        ]);
    }

    public function sendDiscount(Request $request, Product $product, SellerTargetedCoupons $coupons): JsonResponse
    {
        $seller = $request->user()->sellerProfile;
        abort_unless((int) $product->vendor_id === (int) $seller->id, 404);

        $data = $request->validate(SellerTargetedCoupons::interestedRules(), SellerTargetedCoupons::interestedMessages());

        try {
            $sent = $coupons->sendToInterested($seller, $product, (int) $data['percent'], (int) $data['days'], $request->user());
        } catch (\DomainException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json(['message' => __('وصل الخصم لـ :n زبون مهتم.', ['n' => $sent]), 'sent' => $sent]);
    }

    public function thankYouCoupon(Request $request, Order $order, SellerTargetedCoupons $coupons): JsonResponse
    {
        Gate::authorize('viewAsSeller', $order);
        $percent = (int) $request->validate(ThankYouCardController::rules())['percent'];

        $issued = false;
        if ($percent > 0) {
            try {
                $issued = $coupons->thankYou($request->user()->sellerProfile, $order, $percent, $request->user()) !== null;
            } catch (\DomainException $e) {
                return response()->json(['message' => $e->getMessage()], 422);
            }
        }

        return response()->json(['coupon_sent' => $issued]);
    }

    public function thankYouCard(Request $request, Order $order, ThankYouCard $card, PdfService $pdf): Response
    {
        Gate::authorize('viewAsSeller', $order);

        return $pdf->respond($card->render($request->user()->sellerProfile, $order), $card->filename($order));
    }
}
