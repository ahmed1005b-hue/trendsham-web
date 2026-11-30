<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Admin\ShipmentController as WebShipmentController;
use App\Http\Controllers\Admin\ShippingCompanyController;
use App\Http\Resources\OrderResource;
use App\Models\Order;
use App\Models\Shipment;
use App\Models\ShippingCompany;
use Illuminate\Http\Request;

/**
 * شركات الشحن + تحديث شحنة الطلب. تحديث الشحنة يعيد استخدام منطق الويب (الإشعار للعميل وتواريخ الشحن).
 */
class ShippingController extends WebShipmentController
{
    public function companies()
    {
        return response()->json([
            'data' => ShippingCompany::latest()->get()->map(fn ($c) => $this->company($c)),
        ]);
    }

    public function storeCompany(Request $request)
    {
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'phone' => ['nullable', 'string', 'max:50'],
            'tracking_url' => ShippingCompany::trackingUrlRules(),
        ], ShippingCompanyController::messages());

        return response()->json(['data' => $this->company(ShippingCompany::create($validated))], 201);
    }

    /** تعديل رابط تتبع الشركة (فارغ = بلا رابط). */
    public function updateCompanyTracking(Request $request, ShippingCompany $shippingCompany)
    {
        $validated = $request->validate(['tracking_url' => ShippingCompany::trackingUrlRules()], ShippingCompanyController::messages());
        $shippingCompany->update(['tracking_url' => $validated['tracking_url'] ?? null]);

        return response()->json(['data' => $this->company($shippingCompany)]);
    }

    public function toggleCompany(ShippingCompany $shippingCompany)
    {
        $shippingCompany->update(['is_active' => ! $shippingCompany->is_active]);

        return response()->json(['data' => $this->company($shippingCompany)]);
    }

    public function destroyCompany(ShippingCompany $shippingCompany)
    {
        $shippingCompany->delete();

        return response()->json(['message' => 'تم حذف شركة الشحن.']);
    }

    public function update(Request $request, Order $order, Shipment $shipment)
    {
        try {
            $this->save($request, $order, $shipment);
        } catch (\DomainException $e) {
            return response()->json(['message' => __($e->getMessage())], 422);
        }

        return (new OrderResource($order->fresh(['items.vendor', 'payment', 'shipments.shippingCompany', 'shipments.seller', 'user'])))->forStaff();
    }

    private function company(ShippingCompany $c): array
    {
        return [
            'id' => $c->id,
            'name' => $c->name,
            'phone' => $c->phone,
            'tracking_url' => $c->tracking_url,
            'is_active' => (bool) $c->is_active,
        ];
    }
}
