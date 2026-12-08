<?php

namespace App\Http\Controllers\Seller;

use App\Coupons\SellerTargetedCoupons;
use App\Http\Controllers\Controller;
use App\Models\Order;
use App\Services\Pdf\PdfService;
use App\Shipping\ThankYouCard;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\Response;

/** بطاقة شكر للطرد: البائع يختار خصم للطلب الجاي (أو بلا خصم) ثم يطبع البطاقة. */
class ThankYouCardController extends Controller
{
    public static function rules(): array
    {
        return ['percent' => ['required', 'integer', Rule::in([0, ...SellerTargetedCoupons::THANK_YOU_PERCENTS])]];
    }

    public function store(Request $request, Order $order, SellerTargetedCoupons $coupons): RedirectResponse
    {
        Gate::authorize('viewAsSeller', $order);
        $percent = (int) $request->validate(self::rules())['percent'];

        if ($percent > 0) {
            try {
                $coupons->thankYou($request->user()->sellerProfile, $order, $percent, $request->user());
            } catch (\DomainException $e) {
                return back()->with('error', $e->getMessage());
            }
        }

        return redirect()->route('seller.orders.thank-you-card', $order);
    }

    public function show(Request $request, Order $order, ThankYouCard $card, PdfService $pdf): Response
    {
        Gate::authorize('viewAsSeller', $order);

        return $pdf->respond($card->render($request->user()->sellerProfile, $order), $card->filename($order));
    }
}
