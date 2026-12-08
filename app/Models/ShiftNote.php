<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** ملاحظة تسليم الوردية: ما أنجزه الموظف وما بقي معلّقاً لمن بعده. */
class ShiftNote extends Model
{
    /** تظهر الملاحظة لبقية الفريق هذه المدة. */
    public const SHOW_HOURS = 24;

    protected $fillable = ['user_id', 'done', 'pending'];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
