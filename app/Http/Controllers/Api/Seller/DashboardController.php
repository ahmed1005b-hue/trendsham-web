<?php

namespace App\Http\Controllers\Api\Seller;

use App\Http\Controllers\Controller;
use App\Http\Resources\SellerProfileResource;
use App\Models\Order;
use App\Models\Product;
use App\Models\Showcase;
use App\Services\ImageUploadService;
use App\Services\SellerAnalyticsService;
use App\Services\StorefrontAttribution;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;

class DashboardController extends Controller
{
    public function __construct(private readonly ImageUploadService $imageUploadService) {}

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

    public function updateStore(Request $request)
    {
        $vendor = $request->user()->sellerProfile;
        abort_unless($vendor, 404);

        $rawSchedule = $request->input('business_hours_schedule');
        if (is_string($rawSchedule)) {
            $decodedSchedule = trim($rawSchedule) === '' ? null : json_decode($rawSchedule, true);
            $request->merge([
                'business_hours_schedule' => $decodedSchedule === null
                    ? (trim($rawSchedule) === '' ? null : $rawSchedule)
                    : $decodedSchedule,
            ]);
        }

        $validated = $request->validate([
            'store_name' => ['required', 'string', 'max:255'],
            'store_description' => ['nullable', 'string', 'max:2000'],
            'store_contact_phone' => ['nullable', 'string', 'max:32', 'regex:/^\+?[0-9\s().-]{6,32}$/'],
            'store_whatsapp' => ['nullable', 'string', 'max:2048', function ($attribute, $value, $fail) {
                if (preg_match('/^\+?[0-9\s().-]{6,32}$/', $value)) {
                    return;
                }
                $scheme = strtolower((string) parse_url($value, PHP_URL_SCHEME));
                if (! in_array($scheme, ['http', 'https'], true) || ! filter_var($value, FILTER_VALIDATE_URL)) {
                    $fail('أدخل رقم واتساب أو رابطاً آمناً يبدأ بـ http أو https.');
                }
            }],
            'store_instagram' => ['nullable', 'string', 'max:2048', function ($attribute, $value, $fail) {
                $scheme = strtolower((string) parse_url($value, PHP_URL_SCHEME));
                if (! in_array($scheme, ['http', 'https'], true) || ! filter_var($value, FILTER_VALIDATE_URL)) {
                    $fail('أدخل رابطاً آمناً يبدأ بـ http أو https.');
                }
            }],
            'business_hours' => ['nullable', 'string', 'max:2000'],
            'business_hours_schedule' => ['nullable', 'array'],
            'business_hours_schedule.timezone' => ['nullable', 'timezone'],
            'business_hours_schedule.days' => ['required_with:business_hours_schedule', 'array:mon,tue,wed,thu,fri,sat,sun'],
            'business_hours_schedule.days.*' => ['array'],
            'business_hours_schedule.days.*.*.open' => ['required', 'date_format:H:i'],
            'business_hours_schedule.days.*.*.close' => ['required', 'date_format:H:i'],
            'shipping_policy' => ['nullable', 'string', 'max:4000'],
            'dropoff_center_id' => ['sometimes', 'nullable', Rule::exists('shipping_centers', 'id')->where('is_active', true)],
            'courier_pickup' => ['sometimes', 'boolean'],
            'return_policy' => ['nullable', 'string', 'max:4000'],
            'commercial_register' => ['nullable', 'string', 'max:255'],
            'store_logo' => ImageUploadService::validationRules(false),
            'store_banner' => ImageUploadService::validationRules(false),
        ]);

        $newPaths = [];
        foreach (['store_logo', 'store_banner'] as $field) {
            if (! $request->hasFile($field)) {
                unset($validated[$field]);

                continue;
            }

            $path = $this->imageUploadService->store($request->file($field), 'stores');
            if ($path === null) {
                foreach ($newPaths as $newPath) {
                    Storage::disk('public')->delete($newPath);
                }

                return response()->json([
                    'message' => 'الملف المرفوع ليس صورة صالحة، جرّب صورة أخرى.',
                ], 422);
            }

            $newPaths[] = $path;
            $validated[$field] = $path;
        }

        $oldPaths = array_filter([
            $request->hasFile('store_logo') ? $vendor->store_logo : null,
            $request->hasFile('store_banner') ? $vendor->store_banner : null,
        ]);
        $vendor->update($validated);
        foreach ($oldPaths as $oldPath) {
            Storage::disk('public')->delete($oldPath);
        }

        return new SellerProfileResource($vendor);
    }
}
