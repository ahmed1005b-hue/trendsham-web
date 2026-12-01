<?php

namespace App\Http\Controllers\Api\Seller;

use App\Http\Controllers\Controller;
use App\Services\SellerIdentitySubmission;
use Illuminate\Http\Request;

class IdentityDocumentController extends Controller
{
    public function store(Request $request, SellerIdentitySubmission $submission)
    {
        $validated = $request->validate(SellerIdentitySubmission::documentRules(), SellerIdentitySubmission::messages());

        $profile = $request->user()->sellerProfile;
        abort_unless($profile, 404);
        // المتجر الموقوف لا يخرج من الإيقاف بإعادة التوثيق: الإدارة وحدها تعيد تفعيله
        abort_if($profile->isSuspended(), 409, SellerIdentitySubmission::suspendedMessage());
        abort_if(SellerIdentitySubmission::isVerified($profile), 409, 'تم اعتماد هوية متجرك بالفعل.');

        $result = $submission->submit($request, $request->user(), $profile, [
            'identity_type' => $validated['identity_type'] ?? $profile->identity_type,
            'identity_number' => $validated['identity_number'] ?? $profile->identity_number,
        ]);

        return response()->json([
            'message' => $result['legacy']
                ? 'تم استلام وثيقة الهوية. سيبقى متجرك نشطاً أثناء المراجعة.'
                : 'تم إرسال وثيقة الهوية للمراجعة. سنبلغك بعد الاعتماد أو إذا لزم إعادة الإرسال.',
            'status' => $result['legacy'] ? 'approved' : 'pending',
            'identity_review_pending' => true,
        ]);
    }
}
