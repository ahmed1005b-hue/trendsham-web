<?php

namespace App\Console\Commands;

use App\Models\AppNotification;
use App\Models\OrderItem;
use App\Models\Review;
use App\Models\Shipment;
use Illuminate\Console\Command;

/**
 * بعد يومين من تسليم الطرد، يذكّر الزبون يقيّم المنتجات اللي ما قيّمها.
 * تذكير واحد لكل طرد (review_reminded_at)، والطرود الأقدم من أسبوع تُترك.
 */
class RemindReviews extends Command
{
    public const TYPE = 'review_reminder';

    public const AFTER_DAYS = 2;

    public const MAX_AGE_DAYS = 7;

    protected $signature = 'reviews:remind';

    protected $description = 'تذكير الزبائن بتقييم المنتجات بعد استلام الطلب';

    public function handle(): int
    {
        $sent = 0;

        Shipment::query()
            ->where('status', 'delivered')
            ->whereNull('review_reminded_at')
            ->whereBetween('delivered_at', [now()->subDays(self::MAX_AGE_DAYS), now()->subDays(self::AFTER_DAYS)])
            ->with(['order.user', 'seller:id,store_name'])
            ->chunkById(200, function ($shipments) use (&$sent) {
                foreach ($shipments as $shipment) {
                    Shipment::whereKey($shipment->id)->toBase()->update(['review_reminded_at' => now()]);
                    if ($this->remind($shipment)) {
                        $sent++;
                    }
                }
            });

        $this->info("أُرسل {$sent} تذكير بالتقييم.");

        return self::SUCCESS;
    }

    private function remind(Shipment $shipment): bool
    {
        $order = $shipment->order;
        $customer = $order?->user;
        if (! $customer || $customer->role !== 'customer' || $customer->status !== 'active') {
            return false;
        }

        $item = OrderItem::where('order_id', $order->id)
            ->where('vendor_id', $shipment->seller_profile_id)
            ->where('is_gift', false)
            ->whereNotIn('product_id', Review::where('user_id', $customer->id)->select('product_id'))
            ->first(['product_name']);
        if (! $item) {
            return false;
        }

        AppNotification::send(
            $customer->id,
            self::TYPE,
            __('كيف كان طلبك من :store؟', ['store' => $shipment->seller?->store_name ?? '']),
            __('قيّم «:product» بكبسة، وساعد غيرك يختار صح.', ['product' => $item->product_name]),
            route('customer.orders.show', $order),
        );

        return true;
    }
}
