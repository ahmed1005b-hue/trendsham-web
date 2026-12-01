<?php

namespace App\Http\Controllers\Api\Seller;

use App\Http\Controllers\Controller;
use App\Http\Resources\SellerProfileResource;
use App\Models\Order;
use App\Models\Product;
use App\Models\Showcase;
use App\Services\SellerAnalyticsService;
use App\Services\SellerStoreProfileUpdater;
use App\Services\StorefrontAttribution;
use Illuminate\Http\Request;

class DashboardController extends Controller
{
    public function analytics(Request $request, SellerAnalyticsService $analytics)
    {
        $vendor = $request->user()->sellerProfile;
        abort_unless($vendor, 404, 'ليس لديك متجر بعد.');

        $days = in_array((int) $request->query('days'), [7, 14, 30, 90], true) ? (int) $request->query('days') : 30;

        return response()->json([
            'days' => $days,
            ...$analytics->summary($vendor, $days),
        ]);
    }

    public function show(Request $request)
    {
        $vendor = $request->user()->sellerProfile;
        abort_unless($vendor, 404, 'ليس لديك متجر بعد.');

        $wallet = $vendor->walletOrCreate();

        // المبيعات بقاعدة واحدة مع التحليلات والتطبيق (SellerAnalyticsService): لا طلب ملغى ولا طرد ملغى،
        // بعد كوبون البائع والمرتجعات
        $analytics = app(SellerAnalyticsService::class);
        $totals = $analytics->dashboardTotals($vendor);

        // ===== إجماليات =====
        $totalSales = $totals['sales'];
        $ordersCount = $totals['orders'];
        $commissionAmount = $totals['commission'];
        $netProfit = $totalSales - $commissionAmount;
        $itemsCount = $totals['items'];

        // ===== مبيعات آخر 12 شهرًا =====
        $monthlySales = $analytics->salesSeries($vendor->id, now()->startOfMonth()->subMonths(11), now()->endOfMonth(), 'month');
        // ===== مبيعات آخر 14 يومًا =====
        $weeklySales = $analytics->salesSeries($vendor->id, now()->subDays(13)->startOfDay(), now()->endOfDay(), 'day');

        // نمو الشهر الحالي مقارنة بالشهر الماضي (%)
        $thisMonth = $monthlySales[count($monthlySales) - 1]['total'] ?? 0;
        $lastMonth = $monthlySales[count($monthlySales) - 2]['total'] ?? 0;
        $monthlyGrowth = $lastMonth > 0 ? round((($thisMonth - $lastMonth) / $lastMonth) * 100) : null;

        // ===== أفضل المنتجات (بالمبيعات) =====
        $topProducts = $analytics->topSellingProducts($vendor);

        $storeMetrics = app(StorefrontAttribution::class)->dashboardMetrics($vendor->id);

        // ===== تقييم البائع =====
        $sellerRating = $vendor->getSellerRatingAttribute();
        $sellerReviewsCount = $vendor->sellerReviews()->count();

        // ===== تنبيهات المخزون المنخفض =====
        $lowStock = Product::query()
            ->where('vendor_id', $vendor->id)
            ->where('status', 'active')
            ->whereNotNull('admin_approved_at')
            ->whereColumn('stock_quantity', '<=', 'low_stock_threshold')
            ->orderBy('stock_quantity')
            ->limit(10)
            ->get(['id', 'name', 'slug', 'stock_quantity', 'low_stock_threshold'])
            ->map(fn ($p) => [
                'id' => $p->id,
                'name' => $p->name,
                'slug' => $p->slug,
                'stock_quantity' => $p->stock_quantity,
                'low_stock_threshold' => $p->low_stock_threshold,
            ]);

        $pendingShowcasesCount = Showcase::query()
            ->where('seller_id', $vendor->id)
            ->where('status', 'pending_review')
            ->count();

        $recentOrders = Order::releasedToSellers()
            ->whereHas('items', fn ($query) => $query->where('order_items.vendor_id', $vendor->id))
            ->where('status', '!=', 'cancelled')
            ->with('user')
            ->withSum(['items as vendor_subtotal' => fn ($query) => $query->where('order_items.vendor_id', $vendor->id)], 'subtotal')
            ->latest()
            ->limit(5)
            ->get()
            ->map(fn (Order $order) => [
                'id' => $order->id,
                'order_number' => $order->order_number,
                'customer_name' => $order->user?->name,
                'total' => $order->vendor_subtotal / 100,
                'status' => $order->status,
                'created_at' => $order->created_at?->toIso8601String(),
            ]);

        return response()->json([
            'store' => new SellerProfileResource($vendor),
            'wallet_balance' => $wallet->balance / 100,
            'products_count' => $vendor->products()->count(),
            'pending_products_count' => $vendor->products()->where('status', 'active')->whereNull('admin_approved_at')->count(),
            'pending_showcases_count' => $pendingShowcasesCount,
            // المالية
            'total_sales' => $totalSales / 100,
            'orders_count' => $ordersCount,
            'items_sold' => $itemsCount,
            'commission_amount' => $commissionAmount / 100,
            'net_profit' => $netProfit / 100,
            // الرسوم البيانية
            'weekly_sales' => $weeklySales,   // [{date, total}, ...] آخر 14 يوم
            'monthly_sales' => $monthlySales, // [{date, total}, ...] آخر 12 شهر
            'monthly_growth' => $monthlyGrowth,
            ...$storeMetrics,
            // أفضل المنتجات
            'top_products' => $topProducts,
            // تقييم البائع
            'seller_rating' => $sellerRating,
            'seller_reviews_count' => $sellerReviewsCount,
            // المخزون
            'low_stock_products' => $lowStock,
            'low_stock_count' => $lowStock->count(),
            'recent_orders' => $recentOrders,
        ]);
    }

    public function updateStore(Request $request, SellerStoreProfileUpdater $updater)
    {
        $vendor = $request->user()->sellerProfile;
        abort_unless($vendor, 404);

        return new SellerProfileResource($updater->update($request, $vendor));
    }
}
