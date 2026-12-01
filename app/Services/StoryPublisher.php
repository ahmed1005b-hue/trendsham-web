<?php

namespace App\Services;

use App\Accounting\LedgerType;
use App\Models\SellerProfile;
use App\Models\Story;
use Illuminate\Support\Facades\DB;

/**
 * نشر ستوري برسم من محفظة البائع (الموقع والتطبيق): الفحص والخصم وقيد الدفتر والنشر معاً
 * تحت قفل المحفظة، فنشران متزامنان لا يُنزلان الرصيد تحت الصفر، والمحفظة تطابق الدفتر.
 */
class StoryPublisher
{
    public function __construct(private readonly LedgerService $ledger) {}

    /**
     * @param  array{image: string, caption?: ?string, link_url?: ?string}  $attributes
     * @return Story|null null إن لم يكفِ رصيد المحفظة للرسم
     */
    public function publish(SellerProfile $vendor, int $fee, array $attributes): ?Story
    {
        return DB::transaction(function () use ($vendor, $fee, $attributes) {
            if ($fee > 0 && ! $vendor->walletOrCreate()->debitIfAvailable($fee, 'story_fee', ['note' => 'رسم نشر ستوري'])) {
                return null;
            }

            $story = Story::create([
                'vendor_id' => $vendor->id,
                'image' => $attributes['image'],
                'caption' => $attributes['caption'] ?? null,
                'link_url' => $attributes['link_url'] ?? null,
                'amount_paid' => $fee,
                'expires_at' => now()->addHours(24),
            ]);

            if ($fee > 0) {
                $this->ledger->post($vendor->user_id, LedgerType::STORY_FEE, $fee / 100, 0,
                    "رسم نشر ستوري #{$story->id}", 'story', $story->id);
            }

            return $story;
        });
    }
}
