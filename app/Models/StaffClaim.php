<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** موظف استلم مهمة من «شغلي اليوم» كي لا يعمل عليها غيره. */
class StaffClaim extends Model
{
    protected $fillable = ['item_type', 'item_id', 'user_id'];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
