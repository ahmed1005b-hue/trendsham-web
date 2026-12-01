<?php

namespace App\Http\Controllers\Api\Seller;

use App\Http\Controllers\Controller;
use App\Http\Resources\SellerProfileResource;
use App\Services\SellerIdentitySubmission;
use Illuminate\Http\Request;

class ApplicationController extends Controller
{
    public function store(Request $request, SellerIdentitySubmission $submission)
    {
        $user = $request->user();
        $profile = $user->sellerProfile;
        // نفس قاعدة الموقع: المدير لا يقدّم، وفتح متجر جديد بدعوة فقط (صاحب متجر أو حساب بدور بائع دُعي ولم يُنشأ متجره)
        abort_if($user->role === 'admin', 403, __('حساب المدير مخصص لمراجعة طلبات البائعين واعتمادها، وليس لتقديم طلب تحقق كبائع.'));
        if (! $profile && $user->role !== 'seller') {
            return response()->json(['message' => __('فتح المتاجر على تريندشام بدعوة من الإدارة فقط.')], 403);
        }
        // المتجر الموقوف لا يخرج من الإيقاف بإعادة التوثيق: الإدارة وحدها تعيد تفعيله
        abort_if($profile?->isSuspended(), 409, SellerIdentitySubmission::suspendedMessage());
        if (SellerIdentitySubmission::isVerified($profile)) {
            return response()->json(['message' => 'تم اعتماد هوية متجرك بالفعل.'], 409);
        }

        $validated = $request->validate(SellerIdentitySubmission::applicationRules(), SellerIdentitySubmission::messages());

        $result = $submission->submit($request, $user, $profile, [
            'store_name' => $validated['store_name'],
            'store_description' => $validated['store_description'] ?? $profile?->store_description,
            'commercial_register' => $validated['commercial_register'] ?? $profile?->commercial_register,
            'identity_type' => $validated['identity_type'] ?? null,
            'identity_number' => $validated['identity_number'] ?? null,
        ]);

        return response()->json([
            'message' => $result['legacy']
                ? 'تم استلام وثيقة الهوية. سيبقى متجرك نشطاً أثناء المراجعة.'
                : 'تم إرسال طلب التحقق للمراجعة. سنبلغك بعد اعتماد الهوية أو إذا لزم إعادة الإرسال.',
            'data' => $result['profile'] ? new SellerProfileResource($result['profile']) : null,
        ]);
    }
}
