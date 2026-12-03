<?php

namespace App\Http\Controllers;

use App\Models\Shipment;
use App\Shipping\DeliveryProof;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/**
 * صورة الطرد عند التسليم: محفوظة خارج المجلد العام، وتُفتح برابط موقّع مؤقت
 * لا يُعطى إلا لمن يرى الطلب (الزبون، بائع الطرد، فريق المنصة).
 */
class DeliveryPhotoController extends Controller
{
    public function __invoke(Shipment $shipment): BinaryFileResponse
    {
        $path = DeliveryProof::photoPath($shipment);
        abort_unless($path !== null, 404);

        return response()->file($path, ['Cache-Control' => 'private, max-age=1800']);
    }
}
