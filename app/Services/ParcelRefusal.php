<?php

namespace App\Services;

use App\Models\AppNotification;
use App\Models\Order;
use App\Models\Shipment;
use App\Models\User;
use App\Shipping\ShippingDebt;

/**
 * فريق المنصة يسجّل أن الزبون رفض استلام طرد (الموقع والتطبيق): يُلغى الطرد وتعود كمياته،
 * وتُسجَّل أجرة شحنه ديناً على الزبون، ويصل الخبر لبائع الطرد.
 */
class ParcelRefusal
{
    public function __construct(
        private readonly ShippingDebt $debts,
        private readonly StaffActivityLog $log,
    ) {}

    /**
     * @return int أجرة الشحن التي صارت ديناً على الزبون (0 للطلب المدفوع)
     *
     * @throws \DomainException
     */
    public function record(User $staff, Order $order, Shipment $shipment): int
    {
        $debt = $this->debts->recordRefusal($shipment);
        $this->log->order($staff, 'order.refused', $order);

        if ($sellerUserId = $shipment->seller?->user_id) {
            AppNotification::send($sellerUserId, 'seller_order_updated', "تحديث على الطلب #{$order->order_number}",
                'رفض الزبون استلام طردك، فأُلغي وأُعيدت كمياته إلى مخزونك.', route('seller.orders.show', $order));
        }

        return $debt;
    }

    /** رسالة النجاح لمن سجّل الرفض. */
    public function successMessage(Shipment $shipment, int $debt): string
    {
        return $debt > 0
            ? __('سُجّل رفض الاستلام وأُلغي الطلب. أُضيف :fee ديناً على الزبون ومُنع من الدفع عند الاستلام شهراً.', ['fee' => number_format($debt / 100).' ل.س'])
            : __('سُجّل رفض الاستلام وأُلغي الطلب. الطلب كان مدفوعاً: اخصم أجرة الشحن (:fee) مما تعيده للزبون.', ['fee' => number_format(max($shipment->shipping_cost, $shipment->shipping_fee) / 100).' ل.س']);
    }
}
