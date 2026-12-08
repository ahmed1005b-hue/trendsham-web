<?php

namespace App\Services;

use App\Models\ChatConversation;
use App\Models\StaffConversation;
use App\Models\StaffReply;
use App\Models\User;

/** الردود الجاهزة للفريق، مع وضع اسم الزبون أو البائع مكان {الاسم}. */
class StaffReplyBook
{
    /**
     * @return array{title: list<string>, body: list<string>}
     */
    public static function rules(): array
    {
        return [
            'title' => ['required', 'string', 'max:80'],
            'body' => ['required', 'string', 'max:2000'],
        ];
    }

    public function add(User $staff, string $title, string $body): StaffReply
    {
        return StaffReply::create(['title' => trim($title), 'body' => trim($body), 'created_by' => $staff->id]);
    }

    /** صاحب الرد أو المدير فقط يحذفه. */
    public function canDelete(User $staff, StaffReply $reply): bool
    {
        return $staff->isAdmin() || $reply->created_by === $staff->id;
    }

    /**
     * @return list<array{id: int, title: string, body: string, can_delete: bool}>
     */
    public function list(User $staff, ?string $name = null): array
    {
        return StaffReply::query()->orderBy('title')->get()
            ->map(fn (StaffReply $reply) => [
                'id' => $reply->id,
                'title' => $reply->title,
                'body' => $name === null ? $reply->body : $reply->bodyFor($name),
                'can_delete' => $this->canDelete($staff, $reply),
            ])->all();
    }

    public function nameForChat(ChatConversation $chat): string
    {
        return $chat->user?->first_name ?: __('عميلنا العزيز');
    }

    public function nameForSupport(StaffConversation $conversation): string
    {
        return $conversation->vendor?->user?->first_name ?: (string) ($conversation->vendor?->store_name ?? '');
    }
}
