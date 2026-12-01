<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Resources\OrderResource;
use App\Http\Resources\ProductResource;
use App\Models\Order;
use App\Models\Product;
use App\Services\EmployeeWorkload;
use App\Services\OrderArchiver;
use App\Services\StaffActivityLog;
use App\Services\StaffOrderSearch;
use App\Services\StaffOrderStatusChanger;
use App\Services\StaffProductEditor;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class EmployeeController extends Controller
{
    /** أرقام شغل اليوم في الصفحة الرئيسية للموظف (نفس بطاقات الموقع). */
    public function dashboard(Request $request, EmployeeWorkload $workload): JsonResponse
    {
        return response()->json([
            'data' => $workload->countsFor($request->user()),
            'sections' => $request->user()->employeeSections(),
        ]);
    }

    /** نفس بحث وتصفية لوحة الموظف في الموقع (بلا الأرشيف). */
    public function orders(Request $request, StaffOrderSearch $search)
    {
        return OrderResource::collection(
            $search->apply(Order::with('user', 'shipments'), $request->only(['q', 'view', 'status', 'payment', 'store', 'from', 'to']), canSeeArchive: false)
                ->paginate(20)
                ->withQueryString()
        );
    }

    public function showOrder(Order $order)
    {
        abort_if($order->archived_at, 404);
        $order->load('items.vendor', 'payment', 'shipments.shippingCompany', 'shipments.seller', 'user');

        return (new OrderResource($order))->forStaff();
    }

    /** نفس قواعد لوحة الموظف في الموقع (StaffOrderStatusChanger). */
    public function updateOrderStatus(Request $request, Order $order, StaffOrderStatusChanger $changer)
    {
        abort_if($order->archived_at, 404);
        $validated = $request->validate([
            'status' => ['required', Rule::in(StaffOrderStatusChanger::STATUSES)],
            'reason' => ['nullable', 'required_if:status,cancelled', 'string', 'max:500'],
        ], [
            'reason.required_if' => __('اكتب سبب الإلغاء.'),
        ]);

        try {
            $changer->change($request->user(), $order, $validated['status'], $validated['reason'] ?? null);
        } catch (\DomainException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return (new OrderResource($order->fresh(['items.vendor', 'payment', 'shipments.shippingCompany', 'shipments.seller', 'user'])))->forStaff();
    }

    public function archiveOrder(Request $request, Order $order, OrderArchiver $archiver): JsonResponse
    {
        try {
            $archiver->archive($request->user(), $order);
        } catch (\DomainException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json(['message' => 'تمت أرشفة الطلب مع الاحتفاظ بسجله.']);
    }

    public function products(Request $request)
    {
        $filter = $request->string('filter')->toString() ?: 'all';
        $query = Product::with('vendor', 'category', 'primaryImage')->latest();

        match ($filter) {
            'pending' => $query->pendingReview(),
            'live' => $query->publiclyVisible(),
            'draft' => $query->where('status', 'draft'),
            'inactive' => $query->where('status', 'inactive'),
            default => null,
        };

        return ProductResource::collection($query->paginate(20));
    }

    /** نفس تعديل لوحة الموظف في الموقع (StaffProductEditor): قواعد السعر وصورة الكمية وحركة المخزون. */
    public function updateProduct(Request $request, Product $product, StaffProductEditor $editor)
    {
        $editor->update($request, $product, $editor->validate($request));

        return new ProductResource($product->fresh(['vendor', 'category', 'primaryImage']));
    }

    public function archiveProduct(Request $request, Product $product)
    {
        $product->update(['status' => 'inactive']);
        app(StaffActivityLog::class)->product($request->user(), 'product.archive', $product);

        return response()->json(['message' => 'تم إخفاء المنتج مع الاحتفاظ بسجله.']);
    }
}
