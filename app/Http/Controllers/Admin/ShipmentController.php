<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\AppNotification;
use App\Models\Order;
use App\Models\Shipment;
use App\Services\StaffActivityLog;
use App\Services\StaffOrderStatusChanger;
use App\Shipping\ParcelService;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Validation\Rule;

/** المدير والموظف يعدّلان طرد متجر داخل الطلب: شركة الشحن ورقم التتبع والحالة (الحالة عبر ParcelService). */
class ShipmentController extends Controller
{
    /** @var list<string> الحالات التي يختارها الفريق للطرد */
    public const STATUSES = ['pending', 'processing', 'shipped', 'in_transit', 'delivered', 'cancelled'];

    public const DELIVERED_MESSAGE = 'سُلّم هذا الطرد فلا تتغيّر حالته. أي مشكلة بعد التسليم تكون بطلب إرجاع.';

    public const BACKWARD_MESSAGE = 'حالة الطرد تتقدم للأمام فقط، فلا يرجع إلى حالة سابقة.';

    public const SHIPPED_CANCEL_MESSAGE = 'شُحن هذا الطرد فلا يُلغى. إن رفض الزبون الاستلام سجّل «رفض الاستلام»، وإن استلمه فالإرجاع يكون بطلب إرجاع.';

    public function update(Request $request, Order $order, Shipment $shipment)
    {
        try {
            $this->save($request, $order, $shipment);
        } catch (\DomainException $e) {
            return back()->with('error', __($e->getMessage()));
        }

        return back()->with('success', 'تم تحديث بيانات الطرد.');
    }

    /**
     * يحفظ ما أُرسل فقط (شركة الشحن ورقم التتبع لا يُمسحان إن لم يُرسلا)، ثم ينقل الحالة بقواعد الفريق:
     *  - الطرد المُسلَّم لا يتغيّر (ما بعد التسليم طلب إرجاع)، والمشحون لا يُلغى (بل «رفض الاستلام»).
     *  - طرد طلب بطاقة لم يُدفع لا يُجهَّز. الإلغاء بسبب مكتوب يصل للزبون والبائع.
     *  - آخر طرد في طلب مدفوع لا يُلغى من هنا: الإلغاء مع رد المال من صفحة الطلب.
     *
     * @throws \DomainException
     */
    protected function save(Request $request, Order $order, Shipment $shipment): void
    {
        abort_unless($shipment->order_id === $order->id, 404);
        abort_if(! $request->user()->isAdmin() && $order->archived_at, 404);

        $validated = $request->validate([
            'shipping_company_id' => ['nullable', 'exists:shipping_companies,id,deleted_at,NULL'],
            'tracking_number' => ['nullable', 'string', 'max:255'],
            'status' => ['required', Rule::in(self::STATUSES)],
            'reason' => ['nullable', 'string', 'max:500'],
        ]);
        $to = $validated['status'];
        $reason = trim((string) ($validated['reason'] ?? ''));
        if ($to === 'cancelled' && $shipment->status !== 'cancelled' && $reason === '') {
            throw new \DomainException(__('اكتب سبب الإلغاء.'));
        }

        $details = Arr::only($validated, ['shipping_company_id', 'tracking_number']);
        if ($details !== []) {
            $shipment->update($details);
        }

        $from = $shipment->status;
        $parcel = app(ParcelService::class)->change($shipment, $to, function (Shipment $locked, Order $lockedOrder) use ($to) {
            self::assertParcelAllowed($locked, $lockedOrder, $to);
        }, $to === 'cancelled' && $reason !== '' ? 'السبب: '.$reason : null);

        if ($parcel->status === $from) {
            return;
        }
        $store = $parcel->seller?->store_name ?? '';
        app(StaffActivityLog::class)->order($request->user(), $to === 'cancelled' ? 'order.parcel_cancel' : 'order.parcel_status', $order,
            ['store' => $store, 'state' => Shipment::STATUS_LABELS[$to] ?? $to] + ($to === 'cancelled' ? ['reason' => $reason] : []));
        if ($sellerUserId = $parcel->seller?->user_id) {
            AppNotification::send($sellerUserId, 'seller_order_updated', "تحديث على الطلب #{$order->order_number}",
                'غيّر فريق المنصة حالة طردك إلى: '.$parcel->statusLabel().($to === 'cancelled' ? ' — السبب: '.$reason : ''),
                route('seller.orders.show', $order));
        }
    }

    /**
     * حالات الطرد التي يقبلها الخادم الآن (غير حالته الحالية)، للتطبيق بدل إعادة كتابة القواعد.
     *
     * @return list<string>
     */
    public static function nextParcelStatuses(Shipment $shipment, Order $order): array
    {
        if (in_array($shipment->status, Shipment::CLOSED, true)) {
            return [];
        }

        return array_values(array_filter(self::STATUSES, function (string $to) use ($shipment, $order): bool {
            if ($to === $shipment->status) {
                return false;
            }
            try {
                self::assertParcelAllowed($shipment, $order, $to);
            } catch (\DomainException) {
                return false;
            }

            return true;
        }));
    }

    /**
     * قواعد الفريق على طرد مقفول.
     *
     * @throws \DomainException
     */
    public static function assertParcelAllowed(Shipment $locked, Order $lockedOrder, string $to): void
    {
        if ($to === $locked->status) {
            return;
        }
        if ($locked->status === 'delivered') {
            throw new \DomainException(self::DELIVERED_MESSAGE);
        }
        $shipped = (ParcelService::RANK[$locked->status] ?? 0) >= 2;
        // الطرد يتقدم للأمام فقط: الرجوع من «تم الشحن» إلى «قيد المراجعة» كان يسمح بإلغاء طرد خرج فعلاً
        if ($to !== 'cancelled' && (ParcelService::RANK[$to] ?? 0) < (ParcelService::RANK[$locked->status] ?? 0)) {
            throw new \DomainException(self::BACKWARD_MESSAGE);
        }
        if ($to === 'cancelled') {
            if ($shipped) {
                throw new \DomainException(self::SHIPPED_CANCEL_MESSAGE);
            }
            if ($lockedOrder->needsRefundBeforeCancel()
                && $lockedOrder->shipments()->open()->whereKeyNot($locked->id)->doesntExist()) {
                throw new \DomainException(StaffOrderStatusChanger::PAID_CANCEL_MESSAGE);
            }

            return;
        }
        if ($lockedOrder->isAwaitingOnlinePayment()) {
            throw new \DomainException('هذا الطلب ينتظر دفع البطاقة، فلا يُجهَّز قبل تأكيد البنك. يمكنك إلغاؤه فقط.');
        }
    }
}
