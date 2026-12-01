<?php

namespace App\Http\Controllers\Seller;

use App\Http\Controllers\Controller;
use App\Models\Order;
use App\Models\Product;
use App\Models\Showcase;
use App\Returns\Models\ReturnRequest;
use App\Services\SellerAnalyticsService;
use App\Services\SellerStoreProfileUpdater;
use App\Services\StorefrontAttribution;
use Illuminate\Http\Request;

class DashboardController extends Controller
{
    public function analytics(Request $request, SellerAnalyticsService $analytics)
    {
        $vendor = $request->user()->sellerProfile;
        $days = in_array((int) $request->query('days'), [7, 14, 30, 90], true) ? (int) $request->query('days') : 30;

        return view('seller.analytics', [
            'profile' => $vendor,
            'days' => $days,
            'data' => $analytics->summary($vendor, $days),
        ]);
    }

    public function editStore(Request $request)
    {
        $profile = $request->user()->sellerProfile;
        abort_unless($profile, 404);

        return view('seller.store.edit', compact('profile'));
    }

    public function index(Request $request)
    {
        $vendor = $request->user()->sellerProfile;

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

        $wallet = $vendor->walletOrCreate();

        // ===== العروض المؤجّرة قيد المراجعة =====
        $pendingShowcases = Showcase::where('seller_id', $vendor->id)
            ->where('status', 'pending_review')
            ->count();

        // ===== آخر الطلبات (حصة هذا البائع فقط من مبلغ كل طلب) =====
        $recentOrders = Order::releasedToSellers()
            ->whereHas('items', fn ($query) => $query->where('vendor_id', $vendor->id))
            ->where('status', '!=', 'cancelled')
            ->with('user')
            ->withSum(['items as vendor_subtotal' => fn ($query) => $query->where('vendor_id', $vendor->id)], 'subtotal')
            ->latest()
            ->limit(5)
            ->get();

        return view('seller.dashboard', [
            'profile' => $vendor,
            'wallet_balance' => $wallet->balance / 100,
            'products_count' => $vendor->products()->count(),
            'pending_products_count' => $vendor->products()->where('status', 'active')->whereNull('admin_approved_at')->count(),
            'pending_showcases_count' => $pendingShowcases,
            'returns_requested_count' => ReturnRequest::where('seller_profile_id', $vendor->id)->where('status', 'requested')->count(),
            'total_sales' => $totalSales / 100,
            'orders_count' => $ordersCount,
            'items_sold' => $itemsCount,
            'commission_amount' => $commissionAmount / 100,
            'net_profit' => $netProfit / 100,
            'weekly_sales' => $weeklySales,
            'monthly_sales' => $monthlySales,
            'monthly_growth' => $monthlyGrowth,
            ...$storeMetrics,
            'top_products' => $topProducts,
            'seller_rating' => $sellerRating,
            'seller_reviews_count' => $sellerReviewsCount,
            'followers_count' => $vendor->followers()->count(),
            'low_stock_products' => $lowStock,
            'low_stock_count' => $lowStock->count(),
            'recent_orders' => $recentOrders,
        ]);
    }

    public function updateProfile(Request $request, SellerStoreProfileUpdater $updater)
    {
        $vendor = $request->user()->sellerProfile;
        abort_unless($vendor, 404);

        $updater->update($request, $vendor);

        return back()->with('success', 'تم تحديث بيانات المتجر بنجاح.');
    }
}
