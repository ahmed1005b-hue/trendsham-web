<?php

namespace App\Payments;

use App\Models\AppNotification;
use App\Models\Order;
use App\Models\Payment;
use App\Models\PlatformSetting;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * الدفع بتحويل شام كاش (يدوياً حتى تتوفر واجهة ربط من شام كاش):
 * الزبون يحوّل المبلغ لمحفظة المنصة ويكتب رقم العملية، والمدير يطابقه ويؤكد الدفع (PaymentController::markPaid).
 * الطلب ينتظر الدفع مثل البطاقة: لا يصل البائع قبل التأكيد، ويُلغى تلقائياً إن لم يُكتب رقم العملية في المهلة.
 */
class ShamCash
{
    public const METHOD = 'sham_cash';

    /** مهلة كتابة رقم عملية التحويل قبل إلغاء الطلب تلقائياً (بالدقائق). بعد كتابته ينتظر الطلب قرار المدير. */
    public const REFERENCE_TIMEOUT_MINUTES = 120;

    public const DISABLED_MESSAGE = 'الدفع بشام كاش غير متاح حالياً. اختر طريقة دفع أخرى.';

    /** @return array<string, array<int, string>> رقم العملية كما يظهر في تطبيق شام كاش: أرقام وحروف لاتينية وشرطات */
    public static function referenceRules(): array
    {
        return ['reference' => ['required', 'string', 'min:4', 'max:64', 'regex:/^[A-Za-z0-9\-]+$/']];
    }

    /** @return array<string, string> */
    public static function referenceMessages(): array
    {
        return [
            'reference.required' => __('اكتب رقم عملية التحويل.'),
            'reference.regex' => __('اكتب رقم العملية كما يظهر في تطبيق شام كاش: أرقام وحروف لاتينية فقط.'),
        ];
    }

    public static function enabled(): bool
    {
        return trim((string) PlatformSetting::current()->sham_cash_wallet) !== '';
    }

    /**
     * ما يحتاجه الزبون ليحوّل (الموقع والتطبيق)، أو null إن لم يكن الطلب بانتظار تحويل شام كاش.
     *
     * @return array{wallet: string, holder: ?string, amount: int, reference: ?string, submitted_at: ?string, can_submit: bool, deadline: ?string}|null
     */
    public static function instructions(Order $order): ?array
    {
        $payment = self::pendingPayment($order);
        if (! $payment) {
            return null;
        }
        $setting = PlatformSetting::current();

        return [
            'wallet' => (string) $setting->sham_cash_wallet,
            'holder' => $setting->sham_cash_holder,
            'amount' => (int) $order->total,
            'reference' => $payment->payer_reference,
            'submitted_at' => $payment->payer_reference_at?->toIso8601String(),
            'can_submit' => $order->status === 'pending',
            // قبل كتابة رقم العملية فقط: بعدها لا يُلغى تلقائياً
            'deadline' => $payment->payer_reference ? null
                : $order->created_at->copy()->addMinutes(self::REFERENCE_TIMEOUT_MINUTES)->toIso8601String(),
        ];
    }

    /**
     * الزبون يكتب رقم عملية التحويل (أو يصححه) ما دام الطلب قيد المراجعة والدفع لم يُؤكَّد.
     *
     * @throws \DomainException
     */
    public function submitReference(User $user, Order $order, string $reference): Payment
    {
        abort_unless($order->user_id === $user->id, 404);

        $payment = DB::transaction(function () use ($order, $reference) {
            $locked = Order::whereKey($order->id)->lockForUpdate()->firstOrFail();
            $payment = self::pendingPayment($locked);
            if (! $payment || $locked->status !== 'pending') {
                throw new \DomainException(__('هذا الطلب لا ينتظر تحويل شام كاش.'));
            }
            $payment->update(['payer_reference' => $reference, 'payer_reference_at' => now()]);

            return $payment;
        });

        $title = "رقم تحويل شام كاش للطلب #{$order->order_number}";
        $body = 'كتب الزبون رقم العملية '.$reference.' بمبلغ '.number_format($order->total / 100).' ل.س. طابقه في محفظة شام كاش ثم أكّد الدفع.';
        User::query()->where('role', 'admin')->where('status', 'active')->pluck('id')
            ->each(fn (int $adminId) => AppNotification::send($adminId, 'payment_reference', $title, $body, route('admin.orders.show', $order)));

        return $payment;
    }

    /** دفعة شام كاش المعلّقة لطلب لم يُدفع، إن وُجدت. */
    public static function pendingPayment(Order $order): ?Payment
    {
        if ($order->payment_status === 'paid') {
            return null;
        }

        return Payment::where('order_id', $order->id)->where('method', self::METHOD)->where('status', 'pending')->latest('id')->first();
    }
}
