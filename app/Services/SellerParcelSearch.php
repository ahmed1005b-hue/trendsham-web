<?php

namespace App\Services;

use App\Models\SellerProfile;
use App\Models\Shipment;
use Illuminate\Database\Eloquent\Builder;

/**
 * قائمة طلبات البائع (الموقع والتطبيق): صف لكل طرد له، بحالة طرده هو لا حالة الطلب كله.
 * طلب البطاقة يظهر بعد تأكيد دفعه فقط.
 */
class SellerParcelSearch
{
    /** العرض ← عنوانه */
    public const VIEWS = [
        'all' => 'كل الطلبات',
        'new' => 'جديدة',
        'processing' => 'قيد التجهيز',
        'late' => 'متأخرة',
        'shipped' => 'مشحونة',
        'delivered' => 'تم التسليم',
        'cancelled' => 'ملغاة',
    ];

    /** @param  array{q?: mixed, view?: mixed}  $filters */
    public function query(SellerProfile $vendor, array $filters = []): Builder
    {
        return $this->forView($this->base($vendor), $this->view($filters['view'] ?? null))
            ->when($this->search($filters['q'] ?? null), fn (Builder $query, string $term) => $this->applySearch($query, $term))
            ->orderByDesc('order_id');
    }

    /** @return array<string, int> عدد الطرود في كل عرض */
    public function counts(SellerProfile $vendor): array
    {
        $counts = [];
        foreach (array_keys(self::VIEWS) as $view) {
            $counts[$view] = $this->forView($this->base($vendor), $view)->count();
        }

        return $counts;
    }

    public function view(mixed $view): string
    {
        return is_string($view) && isset(self::VIEWS[$view]) ? $view : 'all';
    }

    private function base(SellerProfile $vendor): Builder
    {
        return Shipment::query()
            ->where('seller_profile_id', $vendor->id)
            ->whereHas('order', fn (Builder $order) => $order->releasedToSellers());
    }

    private function forView(Builder $query, string $view): Builder
    {
        return match ($view) {
            'new' => $query->where('status', 'pending'),
            'processing' => $query->where('status', 'processing'),
            'late' => $query->whereIn('status', ['pending', 'processing'])
                ->whereHas('order', fn (Builder $order) => $order->where('created_at', '<=', now()->subDays(EmployeeWorkload::LATE_AFTER_DAYS))),
            'shipped' => $query->whereIn('status', ['shipped', 'in_transit']),
            'delivered' => $query->where('status', 'delivered'),
            'cancelled' => $query->whereIn('status', Shipment::CLOSED),
            default => $query,
        };
    }

    private function search(mixed $term): ?string
    {
        $term = is_string($term) ? trim($term) : '';

        return $term === '' ? null : mb_substr($term, 0, 100);
    }

    /** برقم الطلب أو اسم الزبون أو هاتفه (المحفوظ قد يبدأ بـ 963 بدل 0). */
    private function applySearch(Builder $query, string $term): Builder
    {
        $like = '%'.addcslashes($term, '%_\\').'%';
        $digits = ltrim(preg_replace('/\D/', '', $term) ?? '', '0');

        return $query->whereHas('order', fn (Builder $order) => $order->where(fn (Builder $match) => $match
            ->where('order_number', 'like', $like)
            ->orWhere('shipping_name', 'like', $like)
            ->orWhere('shipping_phone', 'like', $like)
            ->when(strlen($digits) >= 4, fn (Builder $phone) => $phone->orWhere('shipping_phone', 'like', '%'.$digits.'%'))));
    }
}
