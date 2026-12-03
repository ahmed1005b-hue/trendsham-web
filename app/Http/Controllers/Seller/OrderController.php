<?php

namespace App\Http\Controllers\Seller;

use App\Http\Controllers\Controller;
use App\Models\Order;
use App\Services\ImageUploadService;
use App\Services\Pdf\PdfService;
use App\Services\SellerOrderService;
use App\Services\SellerParcelSearch;
use App\Shipping\ParcelLabel;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

class OrderController extends Controller
{
    public function index(Request $request, SellerParcelSearch $search)
    {
        $vendor = $request->user()->sellerProfile;
        $filters = $request->only(['q', 'view']);
        $view = $search->view($filters['view'] ?? null);

        // صف لكل طرد للمتجر بحالة طرده هو؛ طلب البطاقة يظهر بعد تأكيد الدفع فقط
        $parcels = $search->query($vendor, $filters)
            ->with(['order:id,order_number,created_at,shipping_name', 'order.items' => fn ($items) => $items->where('vendor_id', $vendor->id)])
            ->paginate(20)
            ->withQueryString();

        return view('seller.orders.index', [
            'parcels' => $parcels,
            'counts' => $search->counts($vendor),
            'views' => SellerParcelSearch::VIEWS,
            'view' => $view,
            'search' => is_string($filters['q'] ?? null) ? $filters['q'] : '',
            'vendor' => $vendor,
        ]);
    }

    public function show(Request $request, Order $order)
    {
        $vendor = $request->user()->sellerProfile;

        Gate::authorize('viewAsSeller', $order);

        $order->load('items.product.primaryImage', 'user');
        $service = app(SellerOrderService::class);
        $parcel = $service->parcelFor($vendor, $order);

        return view('seller.orders.show', [
            'order' => $order,
            'vendor' => $vendor,
            'parcel' => $parcel,
            'parcelTotals' => $service->parcelTotals($order, $parcel),
            'canRecordRefusal' => $service->canRecordRefusal($parcel),
            'nextStatuses' => $service->nextStatuses($order, $vendor),
            'isShared' => ! $order->isSingleVendor(),
        ]);
    }

    /** ملصق الشحنة PDF: يطبعه البائع ويلصقه على طرده. */
    public function label(Request $request, Order $order, ParcelLabel $label, PdfService $pdf)
    {
        Gate::authorize('viewAsSeller', $order);

        try {
            $bytes = $label->render($request->user()->sellerProfile, $order);
        } catch (\DomainException $e) {
            return back()->with('error', $e->getMessage());
        }

        return $pdf->respond($bytes, $label->filename($order));
    }

    public function updateStatus(Request $request, Order $order)
    {
        $validated = $request->validate([
            'status' => ['required', 'string'],
            'tracking_number' => ['nullable', 'string', 'max:255'],
            'reason' => ['nullable', 'string', 'max:500'],
            'delivery_code' => ['nullable', 'string', 'max:10'],
            'delivery_photo' => ImageUploadService::validationRules(required: false),
        ], ImageUploadService::validationMessages('delivery_photo'));

        try {
            app(SellerOrderService::class)->updateStatus($request->user()->sellerProfile, $order, $validated['status'], $validated['tracking_number'] ?? null, $validated['reason'] ?? null,
                $validated['delivery_code'] ?? null, $request->file('delivery_photo'));
        } catch (\DomainException $e) {
            return back()->with('error', $e->getMessage());
        }

        return back()->with('success', 'تم تحديث حالة الطلب بنجاح.');
    }

    /** الزبون رفض استلام طرد وصّله المتجر بنفسه، أو لم يحضر لاستلامه من المحل. */
    public function refused(Request $request, Order $order)
    {
        $vendor = $request->user()->sellerProfile;
        $service = app(SellerOrderService::class);

        try {
            $service->recordRefusal($vendor, $order);
        } catch (\DomainException $e) {
            return back()->with('error', $e->getMessage());
        }

        return back()->with('success', SellerOrderService::refusalMessage($service->parcelFor($vendor, $order)));
    }
}
