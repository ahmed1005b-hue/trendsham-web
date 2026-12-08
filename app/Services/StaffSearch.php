<?php

namespace App\Services;

use App\Models\ChatConversation;
use App\Models\Order;
use App\Models\Product;
use App\Models\SellerProfile;
use App\Models\StaffConversation;
use App\Models\User;
use App\Returns\Models\ReturnRequest;

/**
 * البحث السريع للفريق (الموقع والتطبيق): مربع واحد يجد الطلب أو الزبون أو المتجر أو المنتج.
 * كل موظف يرى نتائج أقسامه فقط، والمتاجر للمدير.
 */
class StaffSearch
{
    public const MIN_LENGTH = 2;

    public const PER_GROUP = 5;

    public function __construct(private StaffOrderSearch $orders) {}

    /**
     * @return list<array{type: string, id: int, title: string, subtitle: string, slug?: string}>
     */
    public function run(User $staff, string $query): array
    {
        $query = trim(mb_substr($query, 0, 100));
        if (mb_strlen($query) < self::MIN_LENGTH) {
            return [];
        }
        $like = '%'.addcslashes($query, '%_\\').'%';
        $results = [];

        if ($staff->canWorkOn('orders')) {
            $this->orders->apply(Order::query()->with('user:id,first_name,last_name'), ['q' => $query], $staff->isAdmin())
                ->limit(self::PER_GROUP)->get()
                ->each(function (Order $order) use (&$results) {
                    $results[] = ['type' => 'order', 'id' => $order->id,
                        'title' => __('طلب :number', ['number' => $order->order_number]),
                        'subtitle' => trim(($order->user?->name ?? '').' · '.__(Order::STATUS_LABELS[$order->status] ?? $order->status), ' ·')];
                });
        }

        if ($staff->canWorkOn('returns')) {
            ReturnRequest::query()->with('order:id,order_number')
                ->where(fn ($q) => $q->where('number', 'like', $like)
                    ->orWhereHas('order', fn ($order) => $order->where('order_number', 'like', $like)))
                ->latest()->limit(self::PER_GROUP)->get()
                ->each(function (ReturnRequest $return) use (&$results) {
                    $results[] = ['type' => 'return', 'id' => $return->id,
                        'title' => __('إرجاع :number', ['number' => $return->number]),
                        'subtitle' => __('طلب :number', ['number' => $return->order?->order_number ?? ''])];
                });
        }

        if ($staff->canWorkOn('chats')) {
            ChatConversation::query()->with('user:id,first_name,last_name')
                ->whereHas('user', fn ($user) => $this->matchUser($user, $query, $like))
                ->latest()->limit(self::PER_GROUP)->get()
                ->each(function (ChatConversation $chat) use (&$results) {
                    $results[] = ['type' => 'chat', 'id' => $chat->id,
                        'title' => __('محادثة :name', ['name' => $chat->user?->name ?? '']),
                        'subtitle' => $chat->created_at?->format('Y-m-d') ?? ''];
                });
        }

        if ($staff->canWorkOn('support')) {
            StaffConversation::query()->with('vendor:id,store_name')
                ->where(fn ($q) => $q->where('subject', 'like', $like)
                    ->orWhereHas('vendor', fn ($vendor) => $vendor->where('store_name', 'like', $like)))
                ->latest('last_message_at')->limit(self::PER_GROUP)->get()
                ->each(function (StaffConversation $conversation) use (&$results) {
                    $results[] = ['type' => 'support', 'id' => $conversation->id,
                        'title' => (string) $conversation->subject,
                        'subtitle' => (string) ($conversation->vendor?->store_name ?? '')];
                });
        }

        if ($staff->canWorkOn('products')) {
            Product::query()->with('vendor:id,store_name')
                ->where(fn ($q) => $q->where('name', 'like', $like)
                    ->when(ctype_digit($query), fn ($byId) => $byId->orWhere('id', (int) $query)))
                ->latest()->limit(self::PER_GROUP)->get()
                ->each(function (Product $product) use (&$results) {
                    $results[] = ['type' => 'product', 'id' => $product->id, 'slug' => (string) $product->slug,
                        'title' => (string) $product->name,
                        'subtitle' => (string) ($product->vendor?->store_name ?? '')];
                });
        }

        if ($staff->isAdmin()) {
            SellerProfile::query()
                ->where(fn ($q) => $q->where('store_name', 'like', $like)
                    ->orWhereHas('user', fn ($user) => $this->matchUser($user, $query, $like)))
                ->latest()->limit(self::PER_GROUP)->get(['id', 'store_name'])
                ->each(function (SellerProfile $store) use (&$results) {
                    $results[] = ['type' => 'store', 'id' => $store->id,
                        'title' => (string) $store->store_name,
                        'subtitle' => __('متجر')];
                });
        }

        return $results;
    }

    /** الاسم أو الهاتف (بأرقامه فقط) أو البريد. */
    private function matchUser($user, string $query, string $like): void
    {
        $digits = preg_replace('/\D/', '', $query);
        $user->where(fn ($q) => $q->where('first_name', 'like', $like)
            ->orWhere('last_name', 'like', $like)
            ->orWhere('email', 'like', $like)
            ->when(strlen($digits) >= 4, fn ($phone) => $phone->orWhere('phone', 'like', '%'.substr($digits, -9).'%')));
    }
}
