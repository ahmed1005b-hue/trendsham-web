<?php

namespace App\Services;

use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Product;
use App\Models\SellerProfile;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * مؤشرات بيانية للبائع: مبيعات، دخل صافٍ، حالات الطلبات، رصيد المحفظة.
 * يستخدمه الويب والتطبيق (API) — نفس الأرقام في المكانين (التحليلات ولوحة التحكم).
 * المبيعات = بنود تُحسب مبيعاً (OrderItem::countedAsSale: لا طلب ملغى ولا طرد ملغى/مرفوض)
 * بعد كوبون البائع وبعد المرتجعات المستلمة؛ الصافي = المبيعات − العمولة.
 * كل المبالغ تُعاد بالوحدة الكبرى (ل.س) جاهزة للعرض.
 */
class SellerAnalyticsService
{
    /** @param  int  $days  نافذة التحليل الزمنية (افتراضي 30 يوماً) */
    public function summary(SellerProfile $vendor, int $days = 30): array
    {
        $start = now()->subDays($days - 1)->startOfDay();
        $end = now()->endOfDay();

        // نافذة سابقة بنفس الطول (لحساب التغيّر %)
        $prevStart = $start->copy()->subDays($days);
        $prevEnd = $start->copy()->subSecond();

        $current = $this->totals($vendor->id, $start, $end);
        $previous = $this->totals($vendor->id, $prevStart, $prevEnd);
        $sales = $current['sales'];
        $commission = $current['commission'];
        $prevSales = $previous['sales'];
        $prevCommission = $previous['commission'];

        return [
            'days' => $days,
            'totals' => [
                'sales' => $sales / 100,
                'net_profit' => ($sales - $commission) / 100,
                'commission' => $commission / 100,
                'orders' => $current['orders'],
                'items_sold' => $current['items'],
                // متوسط قيمة الطلب
                'avg_order_value' => $current['orders'] > 0 ? round($sales / $current['orders'] / 100) : 0,
            ],
            // التغيّر مقارنة بالنافذة السابقة (%)، null إن لم يكن للسابق مبيعات
            'changes' => [
                'sales' => $prevSales > 0 ? round((($sales - $prevSales) / $prevSales) * 100) : null,
                'net_profit' => $prevSales - $prevCommission > 0
                    ? round(((($sales - $commission) - ($prevSales - $prevCommission)) / ($prevSales - $prevCommission)) * 100)
                    : null,
            ],
            'series' => $this->dailySeries($vendor->id, $start, $end),
            'status_breakdown' => $this->statusBreakdown($vendor->id),
            'wallet' => $this->walletSeries($vendor),
            'top_products' => $this->topProducts($vendor->id, $start, $end),
        ];
    }

    /**
     * إجماليات لوحة التحكم (كل الفترات) بالقروش.
     *
     * @return array{sales: int, commission: int, orders: int, items: int}
     */
    public function dashboardTotals(SellerProfile $vendor): array
    {
        return $this->totals($vendor->id);
    }

    /**
     * سلسلة مبيعات للوحة التحكم بفاصل يومي أو شهري (ل.س).
     *
     * @return list<array{date: string, total: float|int}>
     */
    public function salesSeries(int $vendorId, Carbon $start, Carbon $end, string $interval): array
    {
        $rows = $this->sales($vendorId)
            ->whereBetween('order_items.created_at', [$start, $end])
            ->selectRaw(
                ($interval === 'month' ? "DATE_FORMAT(order_items.created_at, '%Y-%m')" : 'DATE(order_items.created_at)')
                .' as bucket, COALESCE(SUM('.OrderItem::SALE_VALUE_SQL.'), 0) as total'
            )
            ->groupBy('bucket')
            ->pluck('total', 'bucket');

        $series = [];
        $cursor = $interval === 'month' ? $start->copy()->startOfMonth() : $start->copy()->startOfDay();
        while ($cursor <= $end) {
            $key = $interval === 'month' ? $cursor->format('Y-m') : $cursor->format('Y-m-d');
            $series[] = [
                'date' => $key,
                'total' => isset($rows[$key]) ? (int) round((float) $rows[$key]) / 100 : 0,
            ];
            if ($interval === 'month') {
                $cursor->addMonth();
            } else {
                $cursor->addDay();
            }
        }

        return $series;
    }

    /**
     * أفضل 5 منتجات للبائع (كل الفترات) للوحة التحكم؛ منتج بلا مبيعات يظهر بصفر.
     *
     * @return Collection<int, array{id: int, slug: string, name: string, price: float|int, image: ?string, sold_count: int, revenue: float|int}>
     */
    public function topSellingProducts(SellerProfile $vendor): Collection
    {
        $sold = $this->sales($vendor->id)
            ->groupBy('order_items.product_id')
            ->select('order_items.product_id')
            ->selectRaw('SUM('.OrderItem::KEPT_QUANTITY_SQL.') as sold_count')
            ->selectRaw('SUM('.OrderItem::SALE_VALUE_SQL.') as revenue');

        return Product::query()
            ->select(['products.id', 'products.slug', 'products.name', 'products.price'])
            ->leftJoinSub($sold, 'sold', 'sold.product_id', '=', 'products.id')
            ->where('products.vendor_id', $vendor->id)
            ->selectRaw('COALESCE(sold.sold_count, 0) as sold_count')
            ->selectRaw('COALESCE(sold.revenue, 0) as revenue')
            ->orderByDesc('sold_count')
            ->orderBy('products.id')
            ->limit(5)
            ->with('primaryImage')
            ->get()
            ->map(fn ($p) => [
                'id' => $p->id,
                'slug' => $p->slug,
                'name' => $p->name,
                'price' => $p->price / 100,
                'image' => $p->primaryImage ? asset('storage/'.$p->primaryImage->path) : null,
                'sold_count' => (int) $p->sold_count,
                'revenue' => (int) round((float) $p->revenue) / 100,
            ]);
    }

    /** بنود البائع التي تُحسب مبيعاً. */
    private function sales(int $vendorId): Builder
    {
        return OrderItem::query()->countedAsSale()->withReturnedUnits()->where('order_items.vendor_id', $vendorId);
    }

    /** @return array{sales: int, commission: int, orders: int, items: int} */
    private function totals(int $vendorId, ?Carbon $from = null, ?Carbon $to = null): array
    {
        $row = $this->sales($vendorId)
            ->when($from && $to, fn ($q) => $q->whereBetween('order_items.created_at', [$from, $to]))
            ->selectRaw('COALESCE(SUM('.OrderItem::SALE_VALUE_SQL.'), 0) as sales')
            ->selectRaw('COALESCE(SUM('.OrderItem::COMMISSION_SQL.'), 0) as commission')
            ->selectRaw('COUNT(DISTINCT order_items.order_id) as orders')
            ->selectRaw('COALESCE(SUM('.OrderItem::KEPT_QUANTITY_SQL.'), 0) as items')
            ->toBase()
            ->first();

        return [
            'sales' => (int) round((float) $row->sales),
            'commission' => (int) round((float) $row->commission),
            'orders' => (int) $row->orders,
            'items' => (int) $row->items,
        ];
    }

    /** سلسلة يومية: المبيعات وصافي الدخل لكل يوم. */
    private function dailySeries(int $vendorId, Carbon $start, Carbon $end): array
    {
        $rows = $this->sales($vendorId)
            ->whereBetween('order_items.created_at', [$start, $end])
            ->selectRaw('DATE(order_items.created_at) as bucket,
                COALESCE(SUM('.OrderItem::SALE_VALUE_SQL.'), 0) as sales,
                COALESCE(SUM('.OrderItem::COMMISSION_SQL.'), 0) as commission')
            ->groupBy('bucket')
            ->toBase()
            ->get()
            ->keyBy('bucket');

        $series = [];
        $cursor = $start->copy()->startOfDay();
        while ($cursor <= $end) {
            $key = $cursor->format('Y-m-d');
            $row = $rows->get($key);
            $sales = $row ? (int) round((float) $row->sales) : 0;
            $series[] = [
                'date' => $key,
                'sales' => $sales / 100,
                'net_profit' => $row ? ($sales - (int) round((float) $row->commission)) / 100 : 0,
            ];
            $cursor->addDay();
        }

        return $series;
    }

    /** توزيع حالات الطلبات (عدد الطلبات التي فيها منتجات البائع). */
    private function statusBreakdown(int $vendorId): array
    {
        $counts = Order::releasedToSellers()
            ->whereHas('items', fn ($q) => $q->where('order_items.vendor_id', $vendorId))
            ->select('status', DB::raw('COUNT(*) as count'))
            ->groupBy('status')
            ->pluck('count', 'status');

        $breakdown = [];
        foreach (Order::STATUS_LABELS as $status => $label) {
            $breakdown[] = [
                'status' => $status,
                'label' => __($label),
                'count' => (int) ($counts[$status] ?? 0),
            ];
        }

        return $breakdown;
    }

    /** رصيد المحفظة الآن + آخر 8 حركات (منحنى رصيد عبر الزمن). */
    private function walletSeries(SellerProfile $vendor): array
    {
        $wallet = $vendor->walletOrCreate();

        $transactions = $wallet->transactions()
            ->orderByDesc('id')
            ->limit(8)
            ->get()
            ->map(fn ($t) => [
                'type' => $t->type,
                'amount' => $t->amount / 100,
                'balance_after' => $t->balance_after / 100,
                'reason' => $t->reason,
                'date' => optional($t->created_at)->format('Y-m-d H:i'),
            ])
            ->reverse()
            ->values();

        return [
            'balance' => $wallet->balance / 100,
            'transactions' => $transactions,
        ];
    }

    /** أفضل المنتجات داخل النافذة (بعدد المبيعات ثم الإيراد). */
    private function topProducts(int $vendorId, Carbon $start, Carbon $end): array
    {
        return $this->sales($vendorId)
            ->whereBetween('order_items.created_at', [$start, $end])
            ->groupBy('order_items.product_id', 'order_items.product_name')
            ->orderByDesc(DB::raw('SUM('.OrderItem::KEPT_QUANTITY_SQL.')'))
            ->limit(5)
            ->toBase()
            ->get([
                'order_items.product_id',
                'order_items.product_name',
                DB::raw('SUM('.OrderItem::KEPT_QUANTITY_SQL.') as sold_count'),
                DB::raw('SUM('.OrderItem::SALE_VALUE_SQL.') as revenue'),
            ])
            ->map(fn ($row) => [
                'product_id' => (int) $row->product_id,
                'name' => $row->product_name,
                'sold_count' => (int) $row->sold_count,
                'revenue' => (int) round((float) $row->revenue) / 100,
            ])
            ->values()
            ->all();
    }
}
