<?php

namespace App\Http\Controllers\Api\Seller;

use App\Http\Controllers\Controller;
use App\Http\Resources\OrderResource;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Shipment;
use App\Services\ImageUploadService;
use App\Services\Pdf\PdfService;
use App\Services\SellerOrderService;
use App\Services\SellerParcelSearch;
use App\Shipping\DeliveryProof;
use App\Shipping\ParcelLabel;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

/**
 * طلبات منتجات البائع في التطبيق. نفس قواعد لوحة البائع في الموقع (SellerOrderService).
 * يرى البائع منتجاته فقط من كل طلب، لا منتجات المتاجر الأخرى في نفس الطلب.
 */
class OrderController extends Controller
{
    public function __construct(private readonly SellerOrderService $orders) {}

    /**
     * صف لكل طرد للبائع (طلب واحد = صف واحد) بحالة طرده هو، مع البحث والأقسام (نفس الموقع).
     * يحمل منتجاته في الطلب وقيمة طرده والحالات المسموحة الآن.
     */
    public function index(Request $request, SellerParcelSearch $search)
    {
        $vendor = $request->user()->sellerProfile;
        $filters = $request->only(['q', 'view']);

        // تحميل مسبق: لا استعلام لكل صف
        $parcels = $search->query($vendor, $filters)
            ->with(['order:id,order_number,status,created_at,shipping_name', 'order.items' => fn ($items) => $items
                ->where('vendor_id', $vendor->id)->with('product.primaryImage')])
            ->paginate(20);

        $lateBefore = now()->subDays(Shipment::lateAfterDays($vendor->shippingSetting?->prep_days));

        return response()->json([
            'data' => $parcels->getCollection()->map(function (Shipment $parcel) use ($vendor, $lateBefore) {
                $order = $parcel->order;
                $items = $order->items;
                $first = $items->first();

                return [
                    'id' => $parcel->id,
                    'order_id' => $order->id,
                    'order_number' => $order->order_number,
                    'order_status' => $order->status,
                    'created_at' => $order->created_at,
                    'customer_name' => $order->shipping_name,
                    'parcel_status' => $parcel->status,
                    'parcel_status_label' => __($parcel->statusLabel()),
                    'tracking_number' => $parcel->tracking_number,
                    'delivery_mode' => $parcel->delivery_mode ?? 'platform',
                    'seller_delivers' => $parcel->isSellerDelivered(),
                    'total' => $this->orders->parcelTotals($order, $parcel, $items)['total'] / 100,
                    'items_count' => (int) $items->sum('quantity'),
                    'items' => $items->map(fn (OrderItem $item) => [
                        'product_id' => $item->product_id,
                        'product_name' => $item->product_name,
                        'quantity' => (int) $item->quantity,
                    ])->values(),
                    'image' => $first?->product?->primaryImage?->thumb_url,
                    'is_late' => in_array($parcel->status, ['pending', 'processing'], true) && $order->created_at->lte($lateBefore),
                    'next_statuses' => $next = $this->orders->nextStatuses($order, $vendor),
                    // اسم كل حالة تالية بلغة المستخدم (الاستلام من المحل: «جاهز للاستلام»)، كتفاصيل الطلب
                    'next_status_labels' => collect($next)
                        ->mapWithKeys(fn (string $s) => [$s => __(Shipment::labelFor($s, $parcel->delivery_mode))]),
                    'can_print_label' => ! in_array($parcel->status, Shipment::CLOSED, true),
                ];
            })->values(),
            'meta' => [
                'current_page' => $parcels->currentPage(), 'last_page' => $parcels->lastPage(), 'total' => $parcels->total(),
                'view' => $search->view($filters['view'] ?? null),
                'counts' => $search->counts($vendor),
            ],
        ]);
    }

    public function show(Request $request, Order $order)
    {
        $vendor = $request->user()->sellerProfile;
        Gate::authorize('viewAsSeller', $order);

        $parcel = $this->orders->parcelFor($vendor, $order);
        $shared = ! $order->isSingleVendor(); // قبل تحميل بنود المتجر وحده
        $totals = $this->orders->parcelTotals($order, $parcel);

        // طرد البائع في هذا الطلب: كيف يُوصَّل، وكم يحصّل من الزبون، وما الخطوة التالية (مثل صفحة الطلب في الموقع)
        return (new OrderResource($order->load($this->vendorItems($vendor->id))))->forSeller($totals)->additional(['parcel' => [
            'id' => $parcel->id,
            'status' => $parcel->status,
            'status_label' => __($parcel->statusLabel()),
            'delivery_mode' => $parcel->delivery_mode ?? 'platform',
            'delivery_mode_label' => __($parcel->deliveryModeLabel()),
            'seller_delivers' => $parcel->isSellerDelivered(),
            'cod_amount' => (int) $parcel->cod_amount / 100,
            'shipping_fee' => (int) $parcel->shipping_fee / 100,
            'total' => $totals['total'] / 100,
            'tracking_number' => $parcel->tracking_number,
            'shipping_governorate' => $order->shipping_governorate,
            'is_shared' => $shared,
            'next_statuses' => $this->orders->nextStatuses($order, $vendor),
            // اسم كل حالة لطريقة التوصيل (الاستلام من المحل: «جاهز للاستلام» بدل «تم الشحن»)
            'next_status_labels' => collect($this->orders->nextStatuses($order, $vendor))
                ->mapWithKeys(fn (string $s) => [$s => __(Shipment::labelFor($s, $parcel->delivery_mode))]),
            'can_record_refusal' => $this->orders->canRecordRefusal($parcel),
            // كيف ثبت التسليم (رمز الزبون / صورة الطرد / فريق المنصة)
            'delivery_proof' => app(DeliveryProof::class)->summary($parcel),
            'expected_label' => $parcel->expectedLabel(),
            'can_print_label' => ! in_array($parcel->status, Shipment::CLOSED, true),
            // طرد شركة الشحن بعد شحنه: التسليم يسجّله فريق المنصة
            'platform_delivers_note' => ! $parcel->isSellerDelivered() && in_array($parcel->status, ['shipped', 'in_transit'], true)
                ? __(SellerOrderService::PLATFORM_DELIVERS) : null,
        ]]);
    }

    /** ملصق الشحنة PDF (نفس ملصق الموقع). */
    public function label(Request $request, Order $order, ParcelLabel $label, PdfService $pdf)
    {
        Gate::authorize('viewAsSeller', $order);

        try {
            $bytes = $label->render($request->user()->sellerProfile, $order);
        } catch (\DomainException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return $pdf->respond($bytes, $label->filename($order));
    }

    public function updateStatus(Request $request, Order $order)
    {
        $vendor = $request->user()->sellerProfile;
        $validated = $request->validate([
            'status' => ['required', 'string'],
            'tracking_number' => ['nullable', 'string', 'max:255'],
            'reason' => ['nullable', 'string', 'max:500'],
            'delivery_code' => ['nullable', 'string', 'max:10'],
            'delivery_photo' => ImageUploadService::validationRules(required: false),
        ], ImageUploadService::validationMessages('delivery_photo'));

        try {
            $this->orders->updateStatus($vendor, $order, $validated['status'], $validated['tracking_number'] ?? null, $validated['reason'] ?? null,
                $validated['delivery_code'] ?? null, $request->file('delivery_photo'));
        } catch (\DomainException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json([
            'message' => 'تم تحديث حالة الطلب بنجاح',
            'data' => (new OrderResource($order->fresh()->load($this->vendorItems($vendor->id))))
                ->forSeller($this->orders->parcelTotals($order, $this->orders->parcelFor($vendor, $order))),
        ]);
    }

    /** الزبون رفض استلام طرد وصّله المتجر بنفسه، أو لم يحضر لاستلامه من المحل. */
    public function refused(Request $request, Order $order)
    {
        $vendor = $request->user()->sellerProfile;

        try {
            $this->orders->recordRefusal($vendor, $order);
        } catch (\DomainException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json(['message' => SellerOrderService::refusalMessage($this->orders->parcelFor($vendor, $order))]);
    }

    private function vendorItems(int $vendorId): array
    {
        return ['items' => fn ($q) => $q->where('vendor_id', $vendorId)->with('product')];
    }
}
