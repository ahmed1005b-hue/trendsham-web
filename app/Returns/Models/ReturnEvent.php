<?php

namespace App\Returns\Models;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\URL;

/** حدث في سجل المرتجع (actor_id فارغ للنظام). */
class ReturnEvent extends Model
{
    /** صور الإرجاع خاصة (خارج المجلد العام): تُفتح برابط موقّع مؤقت لمن يرى المرتجع. */
    public const PHOTO_DISK = 'local';

    public const PHOTO_LINK_MINUTES = 60;

    protected $fillable = ['return_request_id', 'actor_id', 'actor_role', 'type', 'note', 'photos'];

    protected function casts(): array
    {
        return ['photos' => 'array'];
    }

    /**
     * روابط مؤقتة لصور الحدث (الصفحة نفسها محمية بصلاحية رؤية المرتجع).
     *
     * @return list<string>
     */
    public function photoUrls(): array
    {
        return collect($this->photos ?? [])->keys()
            ->map(fn (int $index) => URL::temporarySignedRoute('returns.photo', now()->addMinutes(self::PHOTO_LINK_MINUTES), [
                'event' => $this->id, 'index' => $index,
            ]))
            ->values()->all();
    }

    public function returnRequest(): BelongsTo
    {
        return $this->belongsTo(ReturnRequest::class);
    }

    public function actor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'actor_id');
    }
}
