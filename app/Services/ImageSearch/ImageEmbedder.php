<?php

namespace App\Services\ImageSearch;

/**
 * يحوّل الصور إلى بصمات (متجهات بطول ثابت، طولها 1) للبحث بالصورة.
 * اليوم: نموذج CLIP مجاني على السيرفر نفسه، فلا تخرج صور الزبائن لأي خدمة خارجية.
 */
interface ImageEmbedder
{
    public function available(): bool;

    /**
     * @param  list<string>  $imagePaths  مسارات مطلقة لصور JPG/PNG/WEBP
     * @return list<list<float>|null> بصمة لكل صورة بنفس الترتيب، أو null لصورة تعذّرت قراءتها
     *
     * @throws \RuntimeException إذا فشلت الأداة كلها
     */
    public function embed(array $imagePaths): array;
}
