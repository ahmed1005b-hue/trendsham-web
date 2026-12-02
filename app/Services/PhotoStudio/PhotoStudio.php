<?php

namespace App\Services\PhotoStudio;

use App\Jobs\EnhanceProductImage;
use App\Models\Product;
use App\Models\ProductImage;
use App\Services\ProductThumbnailService;
use DomainException;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * استوديو صور المنتجات: يشيل خلفية صورة البائع ويضعها على خلفية بيضاء أو مشهد احترافي.
 *
 * - الأصل يبقى محفوظاً في original_path، فيقدر البائع يرجع له أو يجرّب خلفية ثانية.
 * - القصّ (أبطأ خطوة) يُحفظ مرة واحدة لكل صورة أصلية، فتجربة الخلفيات سريعة.
 */
class PhotoStudio
{
    /** حجم الصورة النهائية (مربعة). */
    public const OUTPUT_SIZE = 1200;

    public const PREVIEW_SIZE = 360;

    private const DISK = 'public';

    private const CUTOUT_DISK = 'local';

    public function __construct(
        private BackgroundRemover $remover,
        private SceneComposer $composer,
        private ProductThumbnailService $thumbnails,
    ) {}

    public function enabled(): bool
    {
        return $this->remover->available();
    }

    /**
     * "حسّن صوري تلقائياً": صور المنتج الجديدة (بعد $afterImageId) تُحسَّن في الخلفية.
     *
     * @return int عدد الصور التي ستُحسَّن
     */
    public function enhanceNewImages(bool $requested, Product $product, int $afterImageId): int
    {
        if (! $requested || ! $this->enabled()) {
            return 0;
        }

        $ids = $product->images()->where('id', '>', $afterImageId)->whereNull('original_path')->pluck('id');
        foreach ($ids as $id) {
            EnhanceProductImage::dispatch($id);
        }

        return $ids->count();
    }

    /** @return list<string> */
    public static function sceneKeys(): array
    {
        return array_keys(SceneComposer::SCENES);
    }

    /**
     * معاينة صغيرة لكل خلفية (JPEG بصيغة base64) ليختار البائع.
     *
     * @return list<array{key: string, label: string, preview: string}>
     */
    public function previews(ProductImage $image): array
    {
        $cutout = $this->cutout($image);

        $previews = [];
        foreach (SceneComposer::SCENES as $key => $scene) {
            $previews[] = [
                'key' => $key,
                'label' => __($scene['label']),
                'preview' => 'data:image/jpeg;base64,'.base64_encode($this->composer->compose($cutout, $key, self::PREVIEW_SIZE, 82)),
            ];
        }

        return $previews;
    }

    /** يستبدل الصورة بنسخة على الخلفية المختارة، ويحفظ الأصل للرجوع. */
    public function apply(ProductImage $image, string $scene): ProductImage
    {
        if (! array_key_exists($scene, SceneComposer::SCENES)) {
            throw new DomainException(__('اختر خلفية من القائمة.'));
        }

        $jpeg = $this->composer->compose($this->cutout($image), $scene, self::OUTPUT_SIZE);
        $newPath = 'products/'.Str::random(40).'.jpg';
        Storage::disk(self::DISK)->put($newPath, $jpeg);

        $previous = $image->path;
        $isFirstEdit = $image->original_path === null;

        $image->forceFill([
            'original_path' => $isFirstEdit ? $previous : $image->original_path,
            'path' => $newPath,
        ])->save();

        // الأصل يبقى. نسخة استوديو سابقة لم تعد لازمة.
        $this->thumbnails->delete($previous);
        if (! $isFirstEdit) {
            Storage::disk(self::DISK)->delete($previous);
        }
        $this->thumbnails->generate($newPath);

        return $image;
    }

    /** يرجّع الصورة الأصلية التي رفعها البائع. */
    public function restore(ProductImage $image): ProductImage
    {
        if ($image->original_path === null) {
            throw new DomainException(__('هذه الصورة هي الأصلية.'));
        }

        $studioPath = $image->path;
        $image->forceFill(['path' => $image->original_path, 'original_path' => null])->save();

        Storage::disk(self::DISK)->delete($studioPath);
        $this->thumbnails->delete($studioPath);
        $this->thumbnails->generate($image->path);

        return $image;
    }

    /** يحذف ملفات الاستوديو المرتبطة بصورة محذوفة (الأصل المحفوظ والقصّ). */
    public function forget(ProductImage $image): void
    {
        $source = $image->original_path ?? $image->path;
        Storage::disk(self::CUTOUT_DISK)->delete($this->cutoutPath($source));

        if ($image->original_path !== null) {
            Storage::disk(self::DISK)->delete($image->original_path);
            $this->thumbnails->delete($image->original_path);
        }
    }

    /** المنتج بلا خلفية (PNG)، من الحفظ أو من أداة القصّ. */
    private function cutout(ProductImage $image): string
    {
        if (! $this->enabled()) {
            throw new DomainException(__('استوديو الصور غير متاح حالياً.'));
        }

        $source = $image->original_path ?? $image->path;
        $cachePath = $this->cutoutPath($source);
        $cache = Storage::disk(self::CUTOUT_DISK);

        if ($cache->exists($cachePath)) {
            return (string) $cache->get($cachePath);
        }

        $absolute = Storage::disk(self::DISK)->path($source);
        if (! is_file($absolute)) {
            throw new DomainException(__('لم نجد ملف الصورة. ارفعها من جديد.'));
        }

        try {
            $png = $this->remover->remove($absolute);
        } catch (RuntimeException $e) {
            report($e);

            throw new DomainException(__('تعذّر تجهيز الصورة الآن. جرّب بعد قليل.'));
        }

        $cache->put($cachePath, $png);

        return $png;
    }

    private function cutoutPath(string $source): string
    {
        return 'studio-cutouts/'.sha1($source).'.png';
    }
}
