<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Order;
use App\Models\SellerProfile;
use App\Models\Shipment;
use App\Services\OrderArchiver;
use App\Services\OrderRefundCanceller;
use App\Services\OrderTimeline;
use App\Services\ParcelRefusal;
use App\Services\StaffOrderSearch;
use App\Services\StaffOrderStatusChanger;
use App\Shipping\ParcelService;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class OrderController extends Controller
{
    public function index(Request $request, StaffOrderSearch $search)
    {
        $employeeMode = $request->routeIs('employee.*');
        $filters = $request->only(['q', 'view', 'status', 'payment', 'store', 'from', 'to']);
        $orders = $search->apply(Order::with('user', 'shipments'), $filters, canSeeArchive: ! $employeeMode)
            ->paginate(20)
            ->withQueryString();

        return view('admin.orders.index', [
            'orders' => $orders,
            'employeeMode' => $employeeMode,
            'filters' => $filters,
            'view' => $search->view($filters['view'] ?? null, ! $employeeMode),
            'stores' => SellerProfile::where('status', 'approved')->orderBy('store_name')->pluck('store_name', 'id'),
        ]);
    }

    public function show(Request $request, Order $order, OrderTimeline $timeline, OrderArchiver $archiver)
    {
        $employeeMode = $request->routeIs('employee.*');
        abort_if($employeeMode && $order->archived_at, 404);
        app(ParcelService::class)->ensureFor($order);
        $order->load('items.vendor', 'payment', 'shipments.seller', 'user');

        return view('admin.orders.show', [
            'order' => $order,
            'employeeMode' => $employeeMode,
            'timeline' => $timeline->for($order),
            'archiveBlocker' => $order->archived_at ? null : $archiver->blocker($order),
        ]);
    }

    public function updateStatus(Request $request, Order $order, StaffOrderStatusChanger $changer)
    {
        abort_if($request->routeIs('employee.*') && $order->archived_at, 404);
        $validated = $request->validate([
            'status' => ['required', Rule::in(StaffOrderStatusChanger::STATUSES)],
            'reason' => ['nullable', 'required_if:status,cancelled', 'string', 'max:500'],
        ], [
            'status.in' => __('الدفع يُؤكَّد من زر «تم الدفع»، لا من حالة الطلب.'),
            'reason.required_if' => __('اكتب سبب الإلغاء.'),
        ]);

        try {
            $changer->change($request->user(), $order, $validated['status'], $validated['reason'] ?? null);
        } catch (\DomainException $e) {
            return back()->with('error', $e->getMessage());
        }

        return back()->with('success', 'تم تحديث حالة الطلب.');
    }

    /** إلغاء طلب مدفوع مع تسجيل رد المال للزبون (المدير فقط). */
    public function cancelWithRefund(Request $request, Order $order, OrderRefundCanceller $canceller)
    {
        $validated = $request->validate([
            'reason' => ['required', 'string', 'max:500'],
            'refund_method' => ['required', Rule::in(array_keys(OrderRefundCanceller::METHODS))],
            'refund_note' => ['nullable', 'string', 'max:255'],
        ], [
            'reason.required' => __('اكتب سبب الإلغاء.'),
            'refund_method.required' => __('اختر كيف رُدّ المال للزبون.'),
        ]);

        try {
            $amount = $canceller->cancel($request->user(), $order, $validated['reason'], $validated['refund_method'], $validated['refund_note'] ?? null);
        } catch (\DomainException $e) {
            return back()->with('error', $e->getMessage());
        }

        return back()->with('success', __('أُلغي الطلب وسُجّل رد :amount للزبون.', ['amount' => number_format($amount / 100).' ل.س']));
    }

    /** الزبون رفض استلام طرد: يُلغى الطرد، والمنصة تدفع شحنه وتسجّله ديناً عليه. */
    public function markRefused(Request $request, Order $order, Shipment $shipment, ParcelRefusal $refusal)
    {
        abort_unless($shipment->order_id === $order->id, 404);
        abort_if($request->routeIs('employee.*') && $order->archived_at, 404);

        try {
            $debt = $refusal->record($request->user(), $order, $shipment);
        } catch (\DomainException $e) {
            return back()->with('error', __($e->getMessage()));
        }

        return back()->with('success', $refusal->successMessage($shipment, $debt));
    }

    public function archive(Request $request, Order $order, OrderArchiver $archiver)
    {
        try {
            $archiver->archive($request->user(), $order);
        } catch (\DomainException $e) {
            return back()->with('error', $e->getMessage());
        }

        return redirect()->route($request->routeIs('employee.*') ? 'employee.orders.index' : 'admin.orders.index')
            ->with('success', 'تمت أرشفة الطلب مع الاحتفاظ بسجله.');
    }
}
