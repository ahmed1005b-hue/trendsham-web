<?php

namespace App\Jobs;

use App\Models\AppNotification;
use App\Models\Product;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * «منتج جديد» لمتابعي المتجر، في عملية منفصلة: موافقة المدير لا تنتظر المرور على كل المتابعين،
 * وفشل الإرسال يُعاد تلقائياً. يعالجها queue:work المجدول كل دقيقة (routes/console.php).
 */
class SendNewProductNotices implements ShouldQueue
{
    use Queueable;

    /** محاولات الإعادة عند الفشل (المتابع الذي وصله التنبيه لا يُكرَّر له). */
    public int $tries = 3;

    public function __construct(public int $productId) {}

    /** يرسل «منتج جديد» لكل متابع مرة واحدة، إن بقي المنتج ظاهراً حتى لحظة الإرسال. */
    public function handle(): void
    {
        $product = Product::with('vendor')->find($this->productId);
        if (! $product || ! $product->isLive()) {
            return;
        }

        $link = route('products.show', $product);
        $product->vendor->followers()
            ->whereHas('user', fn ($query) => $query->where('role', 'customer')->where('id', '!=', $product->vendor->user_id))
            ->select('user_id')
            ->chunkById(500, function ($followers) use ($product, $link): void {
                $alreadySent = AppNotification::whereIn('user_id', $followers->pluck('user_id'))
                    ->where('type', 'store_new_product')
                    ->where('link', $link)
                    ->pluck('user_id')
                    ->all();

                foreach ($followers->pluck('user_id')->diff($alreadySent) as $userId) {
                    AppNotification::send(
                        (int) $userId,
                        'store_new_product',
                        'منتج جديد من '.$product->vendor->store_name,
                        'أضاف المتجر منتجاً جديداً. اكتشفه الآن.',
                        $link,
                    );
                }
            }, 'user_id');
    }
}
