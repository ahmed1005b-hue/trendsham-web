<?php

namespace App\Services;

use App\Models\Order;
use Illuminate\Database\Eloquent\Builder;

/**
 * البحث والتصفية في قائمة طلبات المدير والموظف (الموقع والتطبيق بنفس القواعد).
 * «الجديدة» و«المتأخرة» هي نفس أرقام بطاقات الموظف (EmployeeWorkload)، والأرشيف للمدير وحده.
 */
class StaffOrderSearch
{
    /** @var array<string, string> */
    public const VIEWS = [
        'active' => 'الطلبات الحالية',
        'new' => 'جديدة',
        'late' => 'متأخرة',
        'archived' => 'المؤرشفة',
    ];

    /** @var array<string, string> */
    public const PAYMENTS = [
        'paid' => 'مدفوع',
        'unpaid' => 'غير مدفوع',
        'refunded' => 'مُسترد',
    ];

    /**
     * @param  array{q?: mixed, view?: mixed, status?: mixed, payment?: mixed, store?: mixed, from?: mixed, to?: mixed}  $filters
     */
    public function apply(Builder $query, array $filters, bool $canSeeArchive): Builder
    {
        $view = $this->view($filters['view'] ?? null, $canSeeArchive);
        $status = $filters['status'] ?? null;
        $payment = $filters['payment'] ?? null;
        $store = filter_var($filters['store'] ?? null, FILTER_VALIDATE_INT);
        $search = is_string($filters['q'] ?? null) ? trim($filters['q']) : '';

        $view === 'archived' ? $query->whereNotNull('archived_at') : $query->whereNull('archived_at');
        match ($view) {
            'new' => $query->releasedToSellers()->whereIn('status', ['pending', 'paid']),
            'late' => $this->late($query),
            default => null,
        };

        return $query
            ->when($search !== '', fn (Builder $q) => $this->search($q, $search))
            ->when(is_string($status) && isset(Order::STATUS_LABELS[$status]), fn (Builder $q) => $q->where('status', $status))
            ->when($payment === 'paid', fn (Builder $q) => $q->where('payment_status', 'paid'))
            ->when($payment === 'refunded', fn (Builder $q) => $q->where('payment_status', 'refunded'))
            ->when($payment === 'unpaid', fn (Builder $q) => $q->where(fn (Builder $unpaid) => $unpaid
                ->whereNull('payment_status')->orWhereNotIn('payment_status', ['paid', 'refunded'])))
            ->when($store, fn (Builder $q, int $vendorId) => $q->whereHas('items', fn (Builder $items) => $items->where('vendor_id', $vendorId)))
            ->when($this->date($filters['from'] ?? null), fn (Builder $q, string $from) => $q->where('created_at', '>=', $from.' 00:00:00'))
            ->when($this->date($filters['to'] ?? null), fn (Builder $q, string $to) => $q->where('created_at', '<=', $to.' 23:59:59'))
            ->latest()
            ->latest('id');
    }

    /** طلبات وصلت للبائعين ولم تُشحن بعد مضي LATE_AFTER_DAYS أيام. */
    public function late(Builder $query): Builder
    {
        return $query->releasedToSellers()
            ->whereIn('status', ['pending', 'paid', 'processing'])
            ->where('created_at', '<=', now()->subDays(EmployeeWorkload::LATE_AFTER_DAYS));
    }

    /** العرض المطلوب، والموظف لا يرى الأرشيف فيعود للحالية. */
    public function view(mixed $view, bool $canSeeArchive): string
    {
        if (! is_string($view) || ! isset(self::VIEWS[$view]) || ($view === 'archived' && ! $canSeeArchive)) {
            return 'active';
        }

        return $view;
    }

    /** رقم الطلب، أو اسم الزبون أو هاتفه أو بريده، أو اسم المستلم وهاتفه. */
    private function search(Builder $query, string $search): Builder
    {
        $like = '%'.addcslashes(mb_substr($search, 0, 100), '%_\\').'%';
        // هاتف الحساب يُحفظ موحّداً (963933..)، فـ«0933..» يُطابَق بلا الصفر الأول
        $digits = ltrim((string) preg_replace('/\D+/', '', $search), '0');
        $phoneLike = strlen($digits) >= 4 && ! preg_match('/[^\d\s+()-]/', $search) ? '%'.$digits.'%' : $like;

        return $query->where(fn (Builder $q) => $q
            ->where('order_number', 'like', $like)
            ->orWhere('shipping_name', 'like', $like)
            ->orWhere('shipping_phone', 'like', $like)
            ->orWhereHas('user', fn (Builder $user) => $user
                ->where('first_name', 'like', $like)->orWhere('last_name', 'like', $like)
                ->orWhere('email', 'like', $like)->orWhere('phone', 'like', $phoneLike)));
    }

    private function date(mixed $value): ?string
    {
        return is_string($value) && preg_match('/\A\d{4}-\d{2}-\d{2}\z/', $value) && strtotime($value) !== false ? $value : null;
    }
}
