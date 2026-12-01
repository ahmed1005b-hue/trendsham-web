<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Resources\ProductQuestionAnswerResource;
use App\Http\Resources\ProductQuestionResource;
use App\Models\Product;
use App\Models\ProductQuestion;
use App\Services\ProductQuestionService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

class ProductQuestionController extends Controller
{
    public function __construct(private readonly ProductQuestionService $questions) {}

    /**
     * قائمة أسئلة المنتج مع أجوبتها - عامة لأي زائر (زي التقييمات).
     */
    public function index(Product $product)
    {
        abort_unless($product->isLive(), 404);

        $questions = $product->questions()
            ->with(['user', 'answers.user'])
            ->withCount('answers')
            ->paginate(20);

        return ProductQuestionResource::collection($questions);
    }

    /**
     * طرح سؤال جديد على المنتج - يتطلب حساب مسجّل.
     */
    public function store(Request $request, Product $product)
    {
        $question = $this->questions->ask($request, $product);

        return (new ProductQuestionResource($question->load(['user', 'answers'])))
            ->response()
            ->setStatusCode(201);
    }

    /**
     * الإجابة على سؤال - يسمح للبائع صاحب المنتج أو لعميل آخر (تجربة Trendyol
     * حيث يستطيع المشترون المساعدة). جواب البائع يُوسم تلقائياً.
     */
    public function answer(Request $request, ProductQuestion $question)
    {
        $answer = $this->questions->answer($request, $question);

        return (new ProductQuestionAnswerResource($answer->load('user')))
            ->response()
            ->setStatusCode(201);
    }

    /**
     * حذف سؤال - لصاحبه أو للإدارة فقط.
     */
    public function destroy(Request $request, ProductQuestion $question)
    {
        Gate::authorize('deleteAsAskerOrAdmin', $question);

        $question->delete();

        return response()->json(['deleted' => true]);
    }

    /**
     * تبديل تصويت "مفيد" على سؤال.
     */
    public function toggleHelpful(Request $request, ProductQuestion $question)
    {
        $helpful = $this->questions->toggleHelpful($request->user(), $question);

        return response()->json([
            'is_helpful' => $helpful,
            'helpful_count' => $question->fresh()->helpful_count,
        ]);
    }
}
