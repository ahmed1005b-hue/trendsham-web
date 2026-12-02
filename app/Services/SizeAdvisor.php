<?php

namespace App\Services;

use App\Models\Product;
use App\Models\User;
use App\Returns\Models\ReturnRequest;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * مساعد المقاسات لقطع اللبس بمقاسات الأحرف (XS … 4XL).
 *
 * من أين يأتي الاقتراح:
 *  1. مقاس الزبون: من المقاسات التي اشتراها واحتفظ بها (قطعتان أو أكثر)، وإلا من طوله ووزنه وجنسه.
 *  2. مرتجعات الزبون بسبب المقاس: من رجّع L لأنها صغيرة، مقاسه لا يقل عن XL (والعكس).
 *  3. مقاس المنتج: إن رجّع الزبائن هذه القطعة كثيراً لأنها صغيرة نقترح مقاساً أكبر (والعكس)،
 *     وإن قلّت بيانات القطعة نستعمل مرتجعات المتجر كله.
 * كل مرتجع جديد بسبب المقاس يحسّن الاقتراح التالي، دون جداول إضافية.
 */
class SizeAdvisor
{
    public const LETTERS = ['XS', 'S', 'M', 'L', 'XL', 'XXL', 'XXXL', '4XL'];

    /** حدود الوزن (كغ) لكل مقاس: أقل من الرقم = هذا المقاس. الأخير لما فوق. */
    private const WEIGHT_LIMITS = [
        'male' => [55, 64, 74, 84, 95, 106, 118],
        'female' => [48, 55, 63, 72, 82, 93, 105],
        'unknown' => [51, 60, 68, 78, 88, 100, 112],
    ];

    /** طول (سم) يضيف مقاساً للطول، أو ينقص مقاساً للقِصَر. */
    private const HEIGHT_LIMITS = [
        'male' => ['tall' => 188, 'short' => 162],
        'female' => ['tall' => 178, 'short' => 152],
        'unknown' => ['tall' => 184, 'short' => 156],
    ];

    /** أقل عدد مرتجعات مقاس لنحكم أن القطعة صغيرة أو كبيرة. */
    private const PRODUCT_MIN_RETURNS = 2;

    private const STORE_MIN_RETURNS = 4;

    /** نسبة مرتجعات المقاس من القطع المسلّمة حتى تُحسب. */
    private const MIN_RETURN_SHARE = 0.10;

    /** @return array<string, list<mixed>> */
    public static function measurementRules(): array
    {
        return [
            'height_cm' => ['required', 'integer', 'between:100,230'],
            'weight_kg' => ['required', 'integer', 'between:25,250'],
            'gender' => ['nullable', 'in:male,female'],
        ];
    }

    /** @return array<string, string> */
    public static function measurementMessages(): array
    {
        return [
            'height_cm.required' => __('اكتب طولك بالسنتيمتر.'),
            'height_cm.between' => __('اكتب طولك بالسنتيمتر، بين 100 و230.'),
            'weight_kg.required' => __('اكتب وزنك بالكيلو.'),
            'weight_kg.between' => __('اكتب وزنك بالكيلو، بين 25 و250.'),
        ];
    }

    /** يحفظ الطول والوزن، والجنس فقط إن لم يكن محفوظاً. */
    public function saveMeasurements(User $user, array $validated): void
    {
        $user->forceFill([
            'height_cm' => (int) $validated['height_cm'],
            'weight_kg' => (int) $validated['weight_kg'],
            'gender' => $validated['gender'] ?? $user->gender,
        ])->save();
    }

    /** مقاسات الأحرف المتاحة في القطعة، بالترتيب. */
    public function productSizes(Product $product): array
    {
        $variants = $product->relationLoaded('variants')
            ? $product->variants->where('is_active', true)
            : $product->variants()->where('is_active', true)->get();

        $sizes = $variants->pluck('size')->filter()->map(fn ($size) => self::letter((string) $size))->filter()->unique();

        return array_values(array_filter(self::LETTERS, fn ($letter) => $sizes->contains($letter)));
    }

    public function supports(Product $product): bool
    {
        return count($this->productSizes($product)) >= 2;
    }

    /**
     * الاقتراح لهذا الزبون على هذه القطعة. null = القطعة ليست بمقاسات أحرف.
     *
     * @return array{status: string, size?: string, notes?: list<string>, height_cm?: int|null, weight_kg?: int|null}|null
     */
    public function advise(Product $product, ?User $user): ?array
    {
        $sizes = $this->productSizes($product);
        if (count($sizes) < 2) {
            return null;
        }
        if ($user === null) {
            return ['status' => 'login'];
        }

        $measurements = ['height_cm' => $user->height_cm, 'weight_kg' => $user->weight_kg];
        $notes = [];

        $kept = $this->keptSize($user);
        if ($kept !== null) {
            $index = $kept;
            $notes[] = __('حسب المقاسات اللي اشتريتها واحتفظت فيها.');
        } elseif ($user->height_cm && $user->weight_kg) {
            $index = $this->bodyIndex((int) $user->height_cm, (int) $user->weight_kg, $user->gender);
            $notes[] = __('حسب طولك ووزنك.');
        } else {
            return ['status' => 'needs_measurements', ...$measurements];
        }

        [$floor, $ceiling] = $this->returnLimits($user);
        if ($floor !== null && $index < $floor) {
            $index = $floor;
            $notes[] = __('رجّعت قبل قطعة لأنها كانت صغيرة عليك، فكبّرنا المقاس.');
        } elseif ($ceiling !== null && $index > $ceiling) {
            $index = $ceiling;
            $notes[] = __('رجّعت قبل قطعة لأنها كانت كبيرة عليك، فصغّرنا المقاس.');
        }

        [$fit, $fitScope] = $this->productFit($product);
        if ($fit !== 0) {
            $index += $fit;
            $notes[] = match (true) {
                $fit > 0 && $fitScope === 'product' => __('حسب مرتجعات الزبائن، هذه القطعة بتجي صغيرة، فاقترحنا مقاساً أكبر.'),
                $fit > 0 => __('حسب مرتجعات الزبائن، لبس هذا المتجر بيجي صغير، فاقترحنا مقاساً أكبر.'),
                $fitScope === 'product' => __('حسب مرتجعات الزبائن، هذه القطعة بتجي كبيرة، فاقترحنا مقاساً أصغر.'),
                default => __('حسب مرتجعات الزبائن، لبس هذا المتجر بيجي كبير، فاقترحنا مقاساً أصغر.'),
            };
        }

        $ideal = self::LETTERS[max(0, min(count(self::LETTERS) - 1, $index))];
        $size = $this->nearestAvailable($ideal, $sizes);
        if ($size !== $ideal) {
            $notes[] = __('مقاسك :ideal غير متوفر بهذه القطعة، وهذا أقرب مقاس متوفر.', ['ideal' => $ideal]);
        }

        return ['status' => 'ok', 'size' => $size, 'notes' => $notes, ...$measurements];
    }

    /** يوحّد كتابة المقاس: m → M، 2XL → XXL. غير الأحرف → null. */
    public static function letter(string $size): ?string
    {
        $size = strtoupper(str_replace(' ', '', trim($size)));
        $size = ['2XL' => 'XXL', '3XL' => 'XXXL', 'XXXXL' => '4XL'][$size] ?? $size;

        return in_array($size, self::LETTERS, true) ? $size : null;
    }

    private function bodyIndex(int $height, int $weight, ?string $gender): int
    {
        $key = in_array($gender, ['male', 'female'], true) ? $gender : 'unknown';

        $index = count(self::WEIGHT_LIMITS[$key]);
        foreach (self::WEIGHT_LIMITS[$key] as $i => $limit) {
            if ($weight < $limit) {
                $index = $i;
                break;
            }
        }

        if ($height >= self::HEIGHT_LIMITS[$key]['tall']) {
            $index++;
        } elseif ($height <= self::HEIGHT_LIMITS[$key]['short']) {
            $index--;
        }

        return max(0, min(count(self::LETTERS) - 1, $index));
    }

    /** أكثر مقاس احتفظ به الزبون (قطعتان على الأقل)، أو null. */
    private function keptSize(User $user): ?int
    {
        $counts = [];
        foreach ($this->letterItems()->where('orders.user_id', $user->id)->where('orders.status', 'delivered')
            ->whereNotExists(fn ($q) => $q->select(DB::raw(1))->from('return_items')->whereColumn('return_items.order_item_id', 'order_items.id'))
            ->get(['product_variants.size', 'order_items.quantity']) as $row) {
            $letter = self::letter((string) $row->size);
            if ($letter !== null) {
                $counts[$letter] = ($counts[$letter] ?? 0) + (int) $row->quantity;
            }
        }

        if (array_sum($counts) < 2) {
            return null;
        }
        arsort($counts);

        return array_search(array_key_first($counts), self::LETTERS, true);
    }

    /**
     * أصغر وأكبر مقاس يناسب الزبون حسب مرتجعاته بسبب المقاس.
     * القطعة المعروفة بأنها صغيرة/كبيرة لا تُحسب عليه بالكامل.
     *
     * @return array{0: int|null, 1: int|null}
     */
    private function returnLimits(User $user): array
    {
        $floor = null;
        $ceiling = null;

        foreach ($this->sizeReturns()->where('return_requests.user_id', $user->id)
            ->get(['product_variants.size', 'return_requests.reason', 'order_items.product_id']) as $row) {
            $letter = self::letter((string) $row->size);
            if ($letter === null) {
                continue;
            }
            $index = array_search($letter, self::LETTERS, true);
            $fit = ($product = Product::find($row->product_id)) ? $this->productFit($product)[0] : 0;

            if ($row->reason === 'too_small') {
                $floor = max($floor ?? 0, $index + 1 - max(0, $fit));
            } else {
                $ceiling = min($ceiling ?? 99, $index - 1 - min(0, $fit));
            }
        }

        if ($floor !== null && $ceiling !== null && $floor > $ceiling) {
            return [null, null];
        }

        return [$floor, $ceiling];
    }

    /**
     * +1 القطعة صغيرة، -1 كبيرة، 0 لا نعرف. من مرتجعات القطعة، وإلا من مرتجعات المتجر.
     *
     * @return array{0: int, 1: string}
     */
    public function productFit(Product $product): array
    {
        $fit = $this->fitFrom(
            $this->sizeReturns()->where('order_items.product_id', $product->id),
            $this->letterItems()->where('order_items.product_id', $product->id),
            self::PRODUCT_MIN_RETURNS,
        );
        if ($fit !== null) {
            return [$fit, 'product'];
        }

        $storeFit = $this->fitFrom(
            $this->sizeReturns()->where('order_items.vendor_id', $product->vendor_id),
            $this->letterItems()->where('order_items.vendor_id', $product->vendor_id),
            self::STORE_MIN_RETURNS,
        );

        return [$storeFit ?? 0, 'store'];
    }

    /** null = البيانات لا تكفي للحكم. */
    private function fitFrom($returns, $sold, int $minimum): ?int
    {
        /** @var Collection<string, int> $byReason */
        $byReason = $returns->groupBy('return_requests.reason')
            ->select('return_requests.reason', DB::raw('COUNT(*) as aggregate'))
            ->pluck('aggregate', 'reason');
        $small = (int) ($byReason['too_small'] ?? 0);
        $large = (int) ($byReason['too_large'] ?? 0);

        if ($small + $large < $minimum) {
            return null;
        }

        $delivered = (int) $sold->where('orders.status', 'delivered')->sum('order_items.quantity');
        if ($delivered > 0 && ($small + $large) / $delivered < self::MIN_RETURN_SHARE) {
            return 0;
        }

        return match (true) {
            $small >= $minimum && $small >= 2 * $large => 1,
            $large >= $minimum && $large >= 2 * $small => -1,
            default => 0,
        };
    }

    /** قطع الطلبات التي لها مقاس. */
    private function letterItems()
    {
        return DB::table('order_items')
            ->join('orders', 'orders.id', '=', 'order_items.order_id')
            ->join('product_variants', 'product_variants.id', '=', 'order_items.variant_id')
            ->whereNotNull('product_variants.size');
    }

    /** مرتجعات بسبب المقاس (صغير/كبير)، قطعة قطعة. */
    private function sizeReturns()
    {
        return DB::table('return_items')
            ->join('return_requests', 'return_requests.id', '=', 'return_items.return_request_id')
            ->join('order_items', 'order_items.id', '=', 'return_items.order_item_id')
            ->join('product_variants', 'product_variants.id', '=', 'order_items.variant_id')
            ->whereIn('return_requests.reason', [ReturnRequest::REASON_TOO_SMALL, ReturnRequest::REASON_TOO_LARGE]);
    }

    /** @param  list<string>  $available */
    private function nearestAvailable(string $ideal, array $available): string
    {
        $target = array_search($ideal, self::LETTERS, true);
        $best = $available[0];
        $bestDistance = PHP_INT_MAX;
        foreach ($available as $size) {
            $index = array_search($size, self::LETTERS, true);
            // عند التعادل نفضّل الأكبر: القطعة الواسعة قليلاً تُلبس، والضيقة لا.
            $distance = abs($index - $target) * 2 - ($index > $target ? 1 : 0);
            if ($distance < $bestDistance) {
                $best = $size;
                $bestDistance = $distance;
            }
        }

        return $best;
    }
}
