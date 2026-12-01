<?php

namespace App\Http\Controllers\Customer;

use App\Http\Controllers\Controller;
use App\Models\Product;
use App\Models\ProductQuestion;
use App\Services\ProductQuestionService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

class QuestionController extends Controller
{
    public function __construct(private readonly ProductQuestionService $questions) {}

    /**
     * طرح سؤال جديد على منتج (واجهة الويب).
     */
    public function store(Request $request, Product $product)
    {
        $this->questions->ask($request, $product);

        return back()->with('success', 'تم إرسال سؤالك بنجاح!');
    }

    /** صوت «مفيد» على سؤال (نفس زر التطبيق). */
    public function helpful(Request $request, ProductQuestion $question): RedirectResponse
    {
        $this->questions->toggleHelpful($request->user(), $question);

        return back();
    }

    /**
     * الإجابة على سؤال (يستطيع أي عميل الإجابة - تجربة Trendyol،
     * والبائع يُوسم تلقائياً).
     */
    public function answer(Request $request, ProductQuestion $question)
    {
        $this->questions->answer($request, $question);

        return back()->with('success', 'تم نشر إجابتك بنجاح!');
    }

    /**
     * حذف سؤال - لصاحبه فقط (الإدارة تحذف من لوحة الإدارة).
     */
    public function destroy(Request $request, ProductQuestion $question)
    {
        Gate::authorize('delete', $question);

        $question->delete();

        return back()->with('success', 'تم حذف السؤال.');
    }
}
