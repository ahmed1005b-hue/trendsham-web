<?php

namespace App\Services\PhotoStudio;

/**
 * يشيل خلفية صورة منتج ويرجّع PNG شفاف الخلفية.
 * اليوم: نموذج مجاني يعمل على السيرفر نفسه. لاحقاً يمكن ربط خدمة مدفوعة بنفس الواجهة.
 */
interface BackgroundRemover
{
    public function available(): bool;

    /**
     * @param  string  $imagePath  مسار مطلق لصورة JPG/PNG/WEBP
     * @return string بايتات PNG بخلفية شفافة
     *
     * @throws \RuntimeException إذا فشلت الأداة
     */
    public function remove(string $imagePath): string;
}
