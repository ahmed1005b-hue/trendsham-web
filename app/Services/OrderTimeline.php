<?php

namespace App\Services;

use App\Models\Order;
use App\Models\StaffActivity;
use Illuminate\Support\Carbon;

/**
 * السجل الزمني للطلب في صفحة المدير والموظف (الموقع والتطبيق): متى أُنشئ ودُفع، ومتى شُحن كل طرد
 * أو سُلّم أو أُلغي، وما فعله فريق المنصة عليه (من سجل النشاط) بالترتيب.
 */
class OrderTimeline
{
    /** ترتيب الأحداث التي تقع في نفس الثانية. */
    private const ORDER = ['created' => 0, 'paid' => 1, 'staff' => 2];

    private const PAYMENT_METHODS = [
        'card' => 'بطاقة بنكية',
        'cash_on_delivery' => 'الدفع عند الاستلام',
        'wallet' => 'محفظة إلكترونية',
    ];

    /**
     * @return list<array{at: Carbon, kind: string, icon: string, text: string, by: ?string}>
     */
    public function for(Order $order): array
    {
        $order->loadMissing('shipments.seller', 'payments', 'returnRequests');
        $method = $order->payments->sortBy('id')->first()?->method;

        $events = [$this->event($order->created_at, 'created', 'bi-bag-plus',
            __('أنشأ الزبون الطلب').($method ? ' — '.__(self::PAYMENT_METHODS[$method] ?? $method) : ''))];

        foreach ($order->payments->where('status', 'paid')->whereNotNull('paid_at') as $payment) {
            $events[] = $this->event($payment->paid_at, 'paid', 'bi-credit-card', __('دُفع الطلب'));
        }

        $several = $order->shipments->count() > 1;
        foreach ($order->shipments as $parcel) {
            $store = $several ? ' — '.($parcel->seller?->store_name ?? __('المتجر')) : '';
            $events[] = $this->event($parcel->shipped_at, 'shipped', 'bi-truck',
                ($parcel->delivery_mode === 'pickup' ? __('صار الطرد جاهزاً للاستلام من المحل') : __('شُحن الطرد')).$store);
            $events[] = $this->event($parcel->delivered_at, 'delivered', 'bi-check2-circle', __('سُلّم الطرد').$store);
            $events[] = $this->event($parcel->refused_at, 'refused', 'bi-x-octagon', __('رفض الزبون استلام الطرد').$store);
            $events[] = $this->event($parcel->cancelled_at, 'cancelled', 'bi-x-circle', __('أُلغي الطرد').$store);
        }

        foreach ($order->returnRequests as $return) {
            $events[] = $this->event($return->created_at, 'return', 'bi-arrow-return-left', __('طلب الزبون إرجاعاً :number', ['number' => $return->number]));
        }

        // تعذّر قراءة سجل النشاط لا يُفشل صفحة الطلب ولا ردّ العملية
        try {
            $staff = StaffActivity::where('subject_type', 'order')->where('subject_id', $order->id)->orderBy('id')->get();
        } catch (\Throwable $e) {
            report($e);
            $staff = collect();
        }
        foreach ($staff as $activity) {
            $events[] = $this->event($activity->created_at, 'staff', 'bi-person-badge', $activity->description(),
                $activity->actor_name.' ('.__($activity->actor_role === 'admin' ? 'مدير' : 'موظف').')');
        }

        // في نفس الثانية: عمل الموظف قبل أثره (غيّر الحالة إلى «تم الشحن» ثم «شُحن الطرد»)
        return collect($events)->filter()
            ->sortBy([fn (array $a, array $b) => [$a['at']->getTimestamp(), self::ORDER[$a['kind']] ?? 3] <=> [$b['at']->getTimestamp(), self::ORDER[$b['kind']] ?? 3]])
            ->values()->all();
    }

    /**
     * للتطبيق: التاريخ نصاً.
     *
     * @return list<array{at: string, kind: string, text: string, by: ?string}>
     */
    public function forApi(Order $order): array
    {
        return array_map(fn (array $e) => [
            'at' => $e['at']->toIso8601String(),
            'kind' => $e['kind'],
            'text' => $e['text'],
            'by' => $e['by'],
        ], $this->for($order));
    }

    /** @return array{at: Carbon, kind: string, icon: string, text: string, by: ?string}|null */
    private function event(?Carbon $at, string $kind, string $icon, string $text, ?string $by = null): ?array
    {
        return $at ? ['at' => $at, 'kind' => $kind, 'icon' => $icon, 'text' => $text, 'by' => $by] : null;
    }
}
