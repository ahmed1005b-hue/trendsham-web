<?php

namespace App\Services;

use App\Models\ChatConversation;
use App\Models\Order;
use App\Models\Product;
use App\Models\StaffClaim;
use App\Models\StaffConversation;
use App\Models\User;
use App\Returns\Models\ReturnRequest;
use DomainException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * «شغلي اليوم» (الموقع والتطبيق): كل ما ينتظر الفريق، مرتباً من الأعجل،
 * مع «أنا بستلمها» كي لا يعمل موظفان على نفس الشيء.
 */
class StaffWorkQueue
{
    /** بعد هذه المدة بلا تحديث يُعتبر الاستلام منتهياً ويستطيع غيره استلامها. */
    public const CLAIM_HOURS = 12;

    /** أقصى عدد من كل نوع. */
    public const PER_TYPE = 15;

    /**
     * النوع => قسمه، أولويته (الأصغر أعجل)، والموديل.
     *
     * @var array<string, array{section: string, priority: int, model: class-string<Model>}>
     */
    public const TYPES = [
        'chat' => ['section' => 'chats', 'priority' => 1, 'model' => ChatConversation::class],
        'return' => ['section' => 'returns', 'priority' => 2, 'model' => ReturnRequest::class],
        'order' => ['section' => 'orders', 'priority' => 3, 'model' => Order::class],
        'support' => ['section' => 'support', 'priority' => 4, 'model' => StaffConversation::class],
        'product' => ['section' => 'products', 'priority' => 5, 'model' => Product::class],
    ];

    public function __construct(private StaffOrderSearch $orders) {}

    /**
     * مهام أقسام هذا الشخص، الأعجل أولاً ثم الأقدم.
     *
     * @return list<array{type: string, id: int, section: string, title: string, subtitle: string, since: ?string, claim: ?array{mine: bool, name: string}}>
     */
    public function itemsFor(User $staff): array
    {
        $items = [];
        foreach (self::TYPES as $type => $meta) {
            if ($staff->canWorkOn($meta['section'])) {
                array_push($items, ...$this->{$type.'Items'}());
            }
        }

        $claims = $this->activeClaims()->keyBy(fn (StaffClaim $claim) => $claim->item_type.':'.$claim->item_id);

        $items = array_map(function (array $item) use ($claims, $staff) {
            $claim = $claims->get($item['type'].':'.$item['id']);
            $item['claim'] = $claim ? [
                'mine' => $claim->user_id === $staff->id,
                'name' => (string) ($claim->user?->first_name ?: $claim->user?->name),
            ] : null;

            return $item;
        }, $items);

        usort($items, fn (array $a, array $b) => [self::TYPES[$a['type']]['priority'], $a['since'] ?? ''] <=> [self::TYPES[$b['type']]['priority'], $b['since'] ?? '']);

        return $items;
    }

    /**
     * يستلم الموظف المهمة. إن استلمها غيره قبله (ولم تنته مدة استلامه) تُرفض.
     *
     * @throws DomainException
     */
    public function claim(User $staff, string $type, int $id): void
    {
        $this->findItem($staff, $type, $id);

        DB::transaction(function () use ($staff, $type, $id) {
            $claim = StaffClaim::query()->with('user')
                ->where('item_type', $type)->where('item_id', $id)
                ->lockForUpdate()->first();

            if ($claim && $claim->user_id !== $staff->id && $this->isActive($claim)) {
                throw new DomainException(__('استلمها :name قبلك.', ['name' => $claim->user?->first_name ?: $claim->user?->name]));
            }

            $claim ??= new StaffClaim(['item_type' => $type, 'item_id' => $id]);
            $claim->user_id = $staff->id;
            $claim->updated_at = now();
            $claim->save();
        });
    }

    /** يترك الموظف المهمة لغيره (المدير يستطيع ترك أي مهمة). */
    public function release(User $staff, string $type, int $id): void
    {
        $this->findItem($staff, $type, $id);

        StaffClaim::query()->where('item_type', $type)->where('item_id', $id)
            ->when(! $staff->isAdmin(), fn ($q) => $q->where('user_id', $staff->id))
            ->delete();
    }

    /**
     * العنصر إن كان النوع معروفاً وقسمه من أقسام الموظف.
     *
     * @throws DomainException
     */
    private function findItem(User $staff, string $type, int $id): Model
    {
        $meta = self::TYPES[$type] ?? null;
        if (! $meta || ! $staff->canWorkOn($meta['section'])) {
            abort(403);
        }

        return $meta['model']::query()->findOrFail($id);
    }

    private function isActive(StaffClaim $claim): bool
    {
        return $claim->updated_at !== null && $claim->updated_at->gt(now()->subHours(self::CLAIM_HOURS));
    }

    /** @return Collection<int, StaffClaim> */
    private function activeClaims()
    {
        return StaffClaim::query()->with('user:id,first_name,last_name')
            ->where('updated_at', '>', now()->subHours(self::CLAIM_HOURS))
            ->get();
    }

    private function since(mixed $date): ?string
    {
        return $date ? Carbon::parse($date)->toIso8601String() : null;
    }

    /** @return list<array<string, mixed>> */
    private function chatItems(): array
    {
        return ChatConversation::query()->with('user:id,first_name,last_name')
            ->where('status', 'escalated')->whereNotNull('escalated_at')
            ->oldest('escalated_at')->limit(self::PER_TYPE)->get()
            ->map(fn (ChatConversation $chat) => [
                'type' => 'chat', 'id' => $chat->id, 'section' => 'chats',
                'title' => __('زبون طلب يحكي مع موظف'),
                'subtitle' => $chat->user?->name ?: __('زائر'),
                'since' => $this->since($chat->escalated_at),
            ])->all();
    }

    /** @return list<array<string, mixed>> */
    private function returnItems(): array
    {
        return ReturnRequest::query()->with('order:id,order_number')
            ->where('status', 'escalated')
            ->oldest('updated_at')->limit(self::PER_TYPE)->get()
            ->map(fn (ReturnRequest $return) => [
                'type' => 'return', 'id' => $return->id, 'section' => 'returns',
                'title' => __('إرجاع بدو قرار'),
                'subtitle' => __('طلب :number', ['number' => $return->order?->order_number ?? $return->number]),
                'since' => $this->since($return->updated_at),
            ])->all();
    }

    /** @return list<array<string, mixed>> */
    private function orderItems(): array
    {
        return $this->orders->late(Order::query()->whereNull('archived_at'))
            ->reorder()->oldest()->limit(self::PER_TYPE)->get(['id', 'order_number', 'created_at'])
            ->map(fn (Order $order) => [
                'type' => 'order', 'id' => $order->id, 'section' => 'orders',
                'title' => __('طلب متأخر'),
                'subtitle' => __('طلب :number', ['number' => $order->order_number]),
                'since' => $this->since($order->created_at),
            ])->all();
    }

    /** @return list<array<string, mixed>> */
    private function supportItems(): array
    {
        $unread = fn ($messages) => $messages->reorder()->whereNull('read_at')
            ->whereHas('sender', fn ($sender) => $sender->where('role', 'seller'));

        return StaffConversation::query()->open()->with('vendor:id,store_name')
            ->whereHas('messages', $unread)
            ->withMin(['messages as waiting_since' => $unread], 'created_at')
            ->orderBy('waiting_since')->limit(self::PER_TYPE)->get()
            ->map(fn (StaffConversation $conversation) => [
                'type' => 'support', 'id' => $conversation->id, 'section' => 'support',
                'title' => __('بائع ناطر رد'),
                'subtitle' => trim(($conversation->vendor?->store_name ?? '').' - '.$conversation->subject, ' -'),
                'since' => $this->since($conversation->waiting_since),
            ])->all();
    }

    /** @return list<array<string, mixed>> */
    private function productItems(): array
    {
        return Product::query()->pendingReview()
            ->oldest('updated_at')->limit(self::PER_TYPE)->get(['id', 'name', 'updated_at'])
            ->map(fn (Product $product) => [
                'type' => 'product', 'id' => $product->id, 'section' => 'products',
                'title' => __('منتج ناطر مراجعة'),
                'subtitle' => (string) $product->name,
                'since' => $this->since($product->updated_at),
            ])->all();
    }
}
