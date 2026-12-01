<?php

namespace App\Http\Controllers\Customer;

use App\Http\Controllers\Controller;
use App\Services\SellerIdentitySubmission;
use Illuminate\Http\Request;

class SellerApplicationController extends Controller
{
    public function create(Request $request)
    {
        abort_if($request->user()?->role === 'admin', 403, 'حساب المدير مخصص لمراجعة طلبات البائعين واعتمادها، وليس لتقديم طلب تحقق كبائع.');
        $profile = $request->user()->sellerProfile;
        // فتح متجر جديد بدعوة من الإدارة فقط؛ هذه الصفحة لتوثيق هوية متجر موجود
        abort_unless($profile || $request->user()->role === 'seller', 403, __('فتح المتاجر على تريندشام بدعوة من الإدارة فقط.'));
        if (SellerIdentitySubmission::isVerified($profile)) {
            return redirect()->route('seller.dashboard')->with('success', 'تم اعتماد هوية متجرك بالفعل.');
        }

        return view('customer.seller-application', ['sellerProfile' => $profile]);
    }

    public function store(Request $request, SellerIdentitySubmission $submission)
    {
        abort_if($request->user()?->role === 'admin', 403, 'حساب المدير مخصص لمراجعة طلبات البائعين واعتمادها، وليس لتقديم طلب تحقق كبائع.');
        $profile = $request->user()->sellerProfile;
        abort_unless($profile || $request->user()->role === 'seller', 403, __('فتح المتاجر على تريندشام بدعوة من الإدارة فقط.'));
        // المتجر الموقوف لا يخرج من الإيقاف بإعادة التوثيق: الإدارة وحدها تعيد تفعيله
        if ($profile?->isSuspended()) {
            return back()->withErrors(['identity_document' => SellerIdentitySubmission::suspendedMessage()]);
        }
        if (SellerIdentitySubmission::isVerified($profile)) {
            return redirect()->route('seller.dashboard')->with('success', 'متجرك معتمد بالفعل.');
        }

        $validated = $request->validate(SellerIdentitySubmission::applicationRules(), SellerIdentitySubmission::messages());

        $result = $submission->submit($request, $request->user(), $profile, [
            'store_name' => $validated['store_name'],
            'store_description' => $validated['store_description'] ?? $profile?->store_description,
            'commercial_register' => $validated['commercial_register'] ?? $profile?->commercial_register,
            'identity_type' => $validated['identity_type'] ?? null,
            'identity_number' => $validated['identity_number'] ?? null,
        ]);

        $message = $result['legacy']
            ? 'تم استلام وثيقة الهوية. سيبقى متجرك نشطاً أثناء المراجعة، وسنبلغك بعد اعتماد الهوية.'
            : 'تم إرسال طلب التحقق للمراجعة. سنبلغك عند الاعتماد أو إذا لزم إعادة رفع وثيقة أوضح.';

        return redirect()->route('seller.dashboard')->with('success', $message);
    }
}
