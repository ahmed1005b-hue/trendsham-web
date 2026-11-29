<?php

namespace App\Services;

use App\Models\AppNotification;
use App\Models\Payment;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * دفعات قبضها البنك ولا تخص طلباً مدفوعاً، فيجب ردّها للزبون (الموقع والتطبيق، المدير وحده):
 *  - دفع الطلب مرتين، أو أكّد البنك الدفع بعد إلغاء الطلب، أو قبض مبلغاً غير ثمن الطلب.
 * تُحفظ كلها بحالة duplicate حتى يسجّل المدير أنه ردّها (فتصير refunded) ويُبلَّغ الزبون.
 */
class PaymentRefunds
{
    public function __construct(private readonly StaffActivityLog $log) {}

    /** الدفعات التي تنتظر الرد، الأقدم أولاً. */
    public function pending(): Builder
    {
        return Payment::query()
            ->where('status', 'duplicate')
            ->with('order:id,order_number,user_id,status,total', 'order.user:id,first_name,last_name,phone')
            ->oldest('paid_at')
            ->oldest('id');
    }

    /** لماذا تحتاج الدفعة استرجاعاً (للعرض). */
    public static function reason(Payment $payment): string
    {
        $order = $payment->order;

        return match (true) {
            $order === null => __('دفعة بلا طلب'),
            $order->status === 'cancelled' => __('أكّد البنك الدفع بعد إلغاء الطلب'),
            abs((float) $payment->amount - (float) $order->total) > 0.001 && ! Payment::where('order_id', $order->id)
                ->whereKeyNot($payment->id)->where('status', 'paid')->exists() => __('قبض البنك مبلغاً غير ثمن الطلب'),
            default => __('دُفع الطلب مرتين'),
        };
    }

    /**
     * المدير ردّ المبلغ للزبون: تُعلَّم الدفعة «مُستردة» ويُحفظ كيف رُدّت، ويُبلَّغ الزبون.
     *
     * @throws \DomainException
     */
    public function markRefunded(User $admin, Payment $payment, string $method, ?string $note = null): void
    {
        if (! $admin->isAdmin()) {
            throw new \DomainException(__('تسجيل رد المال للمدير وحده.'));
        }
        if (! array_key_exists($method, OrderRefundCanceller::METHODS)) {
            throw new \DomainException(__('اختر كيف رُدّ المال للزبون.'));
        }
        $note = trim((string) $note);

        DB::transaction(function () use ($admin, $payment, $method, $note) {
            $locked = Payment::whereKey($payment->id)->lockForUpdate()->firstOrFail();
            if ($locked->status !== 'duplicate') {
                throw new \DomainException(__('سُجّل رد هذه الدفعة من قبل.'));
            }
            $locked->update([
                'status' => 'refunded',
                'payload' => array_merge((array) $locked->payload, ['refund' => [
                    'method' => $method, 'note' => $note ?: null, 'by' => $admin->id, 'at' => now()->toIso8601String(),
                ]]),
            ]);
            if ($locked->order) {
                $this->log->order($admin, 'payment.refunded', $locked->order, [
                    'amount' => number_format((float) $locked->amount / 100),
                    'method' => $method,
                ] + ($note !== '' ? ['note' => $note] : []));
            }
        });

        $payment->refresh()->loadMissing('order');
        if ($payment->order) {
            AppNotification::send($payment->order->user_id, 'payment_refunded',
                __('أُعيد لك مبلغ دفعة الطلب #:order', ['order' => $payment->order->order_number]),
                __('رُدّ لك :amount ل.س (:method).', [
                    'amount' => number_format((float) $payment->amount / 100),
                    'method' => __(OrderRefundCanceller::METHODS[$method]),
                ]),
                route('customer.orders.show', $payment->order));
        }
    }
}
