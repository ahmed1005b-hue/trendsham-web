<?php

namespace App\Services\ImageSearch;

use App\Models\Product;
use App\Models\ProductImage;
use DomainException;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Storage;
use RuntimeException;

/**
 * البحث بالصورة (الموقع والتطبيق): الزبون يصوّر قطعة فتظهر المنتجات التي تشبهها.
 * لكل صورة منتج بصمة تُحسب مسبقاً (products:index-images كل 5 دقائق)، وصورة الزبون
 * تُحسب بصمتها لحظة البحث ثم تُقارن بها. صورة الزبون لا تُحفظ.
 */
class ImageSearch
{
    public const UNAVAILABLE = 'البحث بالصورة غير متاح حالياً، جرّب البحث بالكلمات.';

    public const UNREADABLE = 'ما قدرنا نقرأ الصورة، جرّب صورة تانية أوضح.';

    /** تظهر المنتجات القريبة من أفضل نتيجة فقط: المنتج المطابق ~0.9، ونوع آخر من المنتجات ~0.6. */
    public const WINDOW = 0.15;

    public function __construct(private ImageEmbedder $embedder) {}

    public function enabled(): bool
    {
        return $this->embedder->available();
    }

    /**
     * المنتجات الظاهرة الأشبه بالصورة، الأشبه أولاً. التشابه في الحقل search_similarity (0 إلى 1).
     *
     * @return Collection<int, Product>
     *
     * @throws DomainException برسالة للزبون إذا تعذّر البحث
     */
    public function similarTo(string $photoPath, int $limit = 24): Collection
    {
        if (! $this->enabled()) {
            throw new DomainException(self::UNAVAILABLE);
        }

        try {
            $query = $this->embedder->embed([$photoPath])[0] ?? null;
        } catch (RuntimeException $e) {
            report($e);
            throw new DomainException(self::UNAVAILABLE);
        }
        if ($query === null) {
            throw new DomainException(self::UNREADABLE);
        }

        $minimum = (float) config('services.image_search.min_similarity', 0.7);
        $best = [];
        $images = ProductImage::query()
            ->whereNotNull('search_vector')
            ->whereColumn('search_vector_path', 'path')
            ->whereIn('product_id', Product::publiclyVisible()->select('id'))
            ->toBase()
            ->select(['product_id', 'search_vector']);

        // أفضل صورة من صور المنتج (كل لون صورة) هي التي تحدد تشابهه
        foreach ($images->cursor() as $image) {
            $vector = ImageVectors::decode($image->search_vector);
            if ($vector === null) {
                continue;
            }
            $score = ImageVectors::similarity($query, $vector);
            if ($score >= $minimum && $score > ($best[$image->product_id] ?? -1.0)) {
                $best[$image->product_id] = $score;
            }
        }

        arsort($best);
        $cutoff = (float) reset($best) - self::WINDOW;
        $best = array_slice(array_filter($best, fn (float $score) => $score >= $cutoff), 0, $limit, true);
        if ($best === []) {
            return new Collection;
        }

        $products = Product::publiclyVisible()
            ->with(['primaryImage', 'images', 'category', 'vendor', 'activeDailyDeal'])
            ->withCount('reviews')
            ->withAvg('reviews', 'rating')
            ->findMany(array_keys($best))
            ->each(fn (Product $product) => $product->setAttribute('search_similarity', round($best[$product->id], 3)));

        return $products->sortByDesc('search_similarity')->values();
    }

    /**
     * يحسب بصمات الصور الجديدة أو التي تغيّرت (مثلاً بعد تحسينها في الاستوديو).
     *
     * @return int عدد الصور التي عولجت
     */
    public function indexPending(int $limit = 200): int
    {
        if (! $this->enabled()) {
            return 0;
        }

        $pending = ProductImage::query()
            ->whereHas('product')
            ->where(fn ($q) => $q->whereNull('search_vector_path')->orWhereColumn('search_vector_path', '!=', 'path'))
            ->orderBy('id')
            ->limit($limit)
            ->get(['id', 'path', 'search_vector_path']);

        if ($pending->isEmpty()) {
            return 0;
        }

        $disk = Storage::disk('public');
        $readable = $pending->filter(fn (ProductImage $image) => $disk->exists($image->path))->values();
        $vectors = $this->embedder->embed($readable->map(fn (ProductImage $image) => $disk->path($image->path))->all());

        foreach ($pending as $image) {
            $index = $readable->search(fn (ProductImage $r) => $r->id === $image->id);
            $vector = $index === false ? null : ($vectors[$index] ?? null);
            // صورة مفقودة أو تالفة تُعلَّم كمعالجة كي لا تُعاد كل مرة؛ تتغير إذا تغيّر مسارها
            ProductImage::whereKey($image->id)->update([
                'search_vector' => $vector === null ? null : ImageVectors::encode($vector),
                'search_vector_path' => $image->path,
            ]);
        }

        return $pending->count();
    }
}
