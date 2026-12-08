<?php

namespace App\Shipping;

use App\Coupons\SellerTargetedCoupons;
use App\Models\Order;
use App\Models\SellerProfile;
use App\Services\Pdf\PdfService;

/**
 * بطاقة شكر بمقاس A6 يطبعها البائع ويحطها جوا الطرد: اسم المتجر، شكر للزبون،
 * وكوبون الطلب الجاي إن بعته البائع، ورمز QR لصفحة المتجر.
 */
class ThankYouCard
{
    public const SIZE = [105, 148];

    public function __construct(
        private readonly PdfService $pdf,
        private readonly SellerTargetedCoupons $coupons,
    ) {}

    public function render(SellerProfile $vendor, Order $order): string
    {
        $coupon = $this->coupons->thankYouCouponFor($vendor, $order);

        return $this->pdf->render('shipping.thank-you-card', [
            'vendor' => $vendor,
            'customerName' => trim(explode(' ', trim((string) $order->shipping_name))[0] ?? ''),
            'coupon' => $coupon,
            'storeUrl' => route('stores.show', $vendor),
        ], [
            'format' => self::SIZE,
            'margin_left' => 8,
            'margin_right' => 8,
            'margin_top' => 10,
            'margin_bottom' => 8,
        ]);
    }

    public function filename(Order $order): string
    {
        return "thank-you-{$order->order_number}.pdf";
    }
}
