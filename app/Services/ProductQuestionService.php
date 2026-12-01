<?php

namespace App\Services;

use App\Models\AppNotification;
use App\Models\Product;
use App\Models\ProductQuestion;
use App\Models\ProductQuestionAnswer;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * أسئلة المنتجات وأجوبتها (الموقع والتطبيق) بنفس القواعد:
 *  - السؤال والجواب والتصويت على منتج ظاهر للزوار فقط.
 *  - أي عميل يجيب (تجربة Trendyol)، وجواب البائع صاحب المنتج يُوسم تلقائياً.
 *  - البائع يُشعَر بالسؤال، وصاحب السؤال بالجواب (إلا إن كان هو المُجيب).
 */
class ProductQuestionService
{
    public function ask(Request $request, Product $product): ProductQuestion
    {
        abort_unless($product->isLive(), 404);

        $validated = $request->validate([
            'question' => ['required', 'string', 'min:5', 'max:1000'],
        ]);

        $user = $request->user();
        $question = $product->questions()->create([
            'user_id' => $user->id,
            'question' => $validated['question'],
        ]);

        // إشعار البائع بسؤال جديد على أحد منتجاته.
        $sellerUserId = $product->vendor?->user_id;
        if ($sellerUserId && $sellerUserId !== $user->id) {
            AppNotification::send(
                $sellerUserId,
                'product_question',
                "سؤال جديد على: {$product->name}",
                mb_substr($validated['question'], 0, 120),
                route('seller.questions.index'),
            );
        }

        return $question;
    }

    public function answer(Request $request, ProductQuestion $question): ProductQuestionAnswer
    {
        abort_unless($question->product?->isLive(), 404);

        $validated = $request->validate([
            'answer' => ['required', 'string', 'min:2', 'max:1000'],
        ]);

        $user = $request->user();
        $isSeller = $user->isSeller()
            && $user->sellerProfile?->id === $question->product->vendor_id;

        return DB::transaction(function () use ($question, $user, $validated, $isSeller) {
            $answer = $question->answers()->create([
                'user_id' => $user->id,
                'answer' => $validated['answer'],
                'is_seller_answer' => $isSeller,
            ]);

            // إشعار صاحب السؤال بوجود رد (إن لم يكن هو نفسه المُجيب).
            if ($question->user_id !== $user->id) {
                $from = $isSeller ? 'البائع' : 'أحد العملاء';
                AppNotification::send(
                    $question->user_id,
                    'product_question_answer',
                    "{$from} أجاب على سؤالك",
                    mb_substr($validated['answer'], 0, 120),
                    route('products.show', $question->product),
                );
            }

            return $answer;
        });
    }

    /** صوت «مفيد» على سؤال منتج ظاهر. يُرجع هل صار مفيداً. */
    public function toggleHelpful(User $user, ProductQuestion $question): bool
    {
        abort_unless($question->product?->isLive(), 404);

        return $question->toggleHelpfulFor($user);
    }
}
