<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Facades\DB;

class ProductQuestion extends Model
{
    use SoftDeletes;

    protected $fillable = ['product_id', 'user_id', 'question', 'helpful_count'];

    public function product()
    {
        return $this->belongsTo(Product::class);
    }

    public function user()
    {
        return $this->belongsTo(User::class);
    }

    public function answers()
    {
        return $this->hasMany(ProductQuestionAnswer::class)->oldest();
    }

    public function helpfulVotes()
    {
        return $this->hasMany(ProductQuestionHelpfulVote::class);
    }

    public function hasAnswer(): bool
    {
        return $this->answers()->exists();
    }

    /**
     * يقلب صوت «مفيد» للمستخدم تحت قفل السؤال (الموقع والتطبيق). يعيد هل أصبح مفيداً عنده.
     */
    public function toggleHelpfulFor(User $user): bool
    {
        return DB::transaction(function () use ($user): bool {
            $question = self::query()->whereKey($this->id)->lockForUpdate()->firstOrFail();
            $existing = $question->helpfulVotes()->where('user_id', $user->id)->first();

            if ($existing) {
                $existing->delete();
                $question->decrement('helpful_count');
            } else {
                $question->helpfulVotes()->create(['user_id' => $user->id]);
                $question->increment('helpful_count');
            }

            return $existing === null;
        });
    }

    public function isHelpfulBy(?User $user): bool
    {
        if (! $user) {
            return false;
        }

        return $this->helpfulVotes()->where('user_id', $user->id)->exists();
    }
}
