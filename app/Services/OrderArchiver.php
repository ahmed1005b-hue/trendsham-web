<?php

namespace App\Services;

use App\Models\Order;
use App\Models\User;
use App\Returns\Models\ReturnRequest;
use App\Returns\ReturnSettings;
use Illuminate\Support\Carbon;

/**
 * الأرشفة تُخفي الطلب من قائمة العمل مع بقاء سجله. لا يُؤرشف إلا طلب انتهى العمل عليه:
 * ملغى، أو مُسلَّم انتهت مدة إرجاعه. وما عليه طلب إرجاع لم يُحسم يبقى ظاهراً.
 */
class OrderArchiver
{
    public const NOT_FINISHED = 'لا يُؤرشف إلا طلب ملغى، أو طلب مُسلَّم انتهت مدة إرجاعه.';

    public const RETURN_WINDOW_OPEN = 'مدة الإرجاع لم تنتهِ بعد، فقد يطلب الزبون إرجاعاً. يُؤرشف بعد :date.';

    public const OPEN_RETURN = 'على الطلب طلب إرجاع لم يُحسم بعد.';

    public function __construct(
        private readonly ReturnSettings $settings,
        private readonly StaffActivityLog $log,
    ) {}

    /** لماذا لا يُؤرشف الطلب الآن؟ null إن كان جاهزاً للأرشفة. */
    public function blocker(Order $order): ?string
    {
        if (! in_array($order->status, ['cancelled', 'delivered'], true)) {
            return __(self::NOT_FINISHED);
        }

        $openReturn = $order->returnRequests()->where(fn ($q) => $q->whereIn('status', ReturnRequest::OPEN)
            ->orWhere(fn ($disputable) => $disputable->where('status', 'rejected')->where('dispute_by', '>', now())))->exists();
        if ($openReturn) {
            return __(self::OPEN_RETURN);
        }

        if ($order->status === 'delivered') {
            $deliveredAt = $order->shipments()->open()->max('delivered_at') ?? $order->updated_at;
            $windowEnds = Carbon::parse($deliveredAt)->addDays($this->settings->windowDays());
            if ($windowEnds->isFuture()) {
                return __(self::RETURN_WINDOW_OPEN, ['date' => $windowEnds->format('Y-m-d')]);
            }
        }

        return null;
    }

    /** @throws \DomainException */
    public function archive(User $staff, Order $order): void
    {
        if ($order->archived_at !== null) {
            return;
        }
        if ($reason = $this->blocker($order)) {
            throw new \DomainException($reason);
        }

        $order->update(['archived_at' => now()]);
        $this->log->order($staff, 'order.archive', $order);
    }
}
