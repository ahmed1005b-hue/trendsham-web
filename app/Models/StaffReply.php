<?php

namespace App\Models;

use Database\Factories\StaffReplyFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** رد جاهز يشترك فيه فريق المنصة. {الاسم} (أو {name}) يُستبدل باسم الطرف الآخر. */
class StaffReply extends Model
{
    /** @use HasFactory<StaffReplyFactory> */
    use HasFactory;

    public const NAME_PLACEHOLDER = '{الاسم}';

    /** نفس الخانة لمن يكتب الرد بالإنكليزية أو التركية. */
    public const NAME_PLACEHOLDER_LATIN = '{name}';

    protected $fillable = ['title', 'body', 'created_by'];

    public function author(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /** النص بعد وضع الاسم مكان {الاسم}. */
    public function bodyFor(string $name): string
    {
        return str_replace([self::NAME_PLACEHOLDER, self::NAME_PLACEHOLDER_LATIN], $name, $this->body);
    }

    /** الخانة كما تُعرض بلغة الواجهة الحالية. */
    public static function placeholder(): string
    {
        return app()->getLocale() === 'ar' ? self::NAME_PLACEHOLDER : self::NAME_PLACEHOLDER_LATIN;
    }
}
