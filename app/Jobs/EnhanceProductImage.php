<?php

namespace App\Jobs;

use App\Models\ProductImage;
use App\Services\PhotoStudio\PhotoStudio;
use DomainException;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * "حسّن صوري تلقائياً" عند حفظ المنتج: يشيل خلفية الصورة ويضعها على خلفية بيضاء،
 * في عملية منفصلة حتى لا ينتظر البائع (حوالي 10 ثوانٍ للصورة). الأصل يبقى للرجوع.
 * يعالجها queue:work المجدول كل دقيقة (routes/console.php).
 */
class EnhanceProductImage implements ShouldQueue
{
    use Queueable;

    public const SCENE = 'white';

    public int $tries = 2;

    public int $timeout = 150;

    public function __construct(public int $imageId) {}

    public function handle(PhotoStudio $studio): void
    {
        $image = ProductImage::find($this->imageId);

        // حُذفت، أو حسّنها البائع بنفسه قبل وصول الدور.
        if (! $image || $image->original_path !== null || ! $studio->enabled()) {
            return;
        }

        try {
            $studio->apply($image, self::SCENE);
        } catch (DomainException) {
            // صورة لا يظهر فيها منتج واضح: تبقى كما رفعها البائع.
        }
    }
}
