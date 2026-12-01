<?php

namespace App\Observers;

use App\Jobs\SendNewProductNotices;
use App\Models\Product;
use App\Services\PriceDropNotifier;

class ProductObserver
{
    public function created(Product $product): void
    {
        $this->notifyFollowers($product);
    }

    public function updated(Product $product): void
    {
        if ($product->wasChanged(['status', 'admin_approved_at'])) {
            $this->notifyFollowers($product);
        }

        if ($product->wasChanged('price')) {
            app(PriceDropNotifier::class)->handle($product, (int) $product->getOriginal('price'), (int) $product->price);
        }
    }

    /** تنبيه متابعي المتجر في عملية منفصلة (SendNewProductNotices): موافقة المدير لا تنتظر المتابعين. */
    private function notifyFollowers(Product $product): void
    {
        if (! $product->isLive()) {
            return;
        }

        SendNewProductNotices::dispatch($product->id);
    }
}
