<?php

namespace App\Services;

use App\Models\AppNotification;
use App\Models\SellerIdentityReview;
use App\Models\SellerProfile;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/**
 * مراجعة هوية المتجر من الإدارة (الموقع والتطبيق) بنفس القواعد:
 *  - المتجر الموقوف لا يُراجَع حتى يُعاد تفعيله.
 *  - لا «هوية موثّقة» دون وثيقة محفوظة فعلاً.
 *  - الرفض يحتاج سبباً (جاهزاً أو مكتوباً)، والبائع القديم المعتمد يبقى نشطاً ويُطلب منه إعادة الإرسال.
 *  - كل قرار يُسجَّل في سجل المراجعات ويصل البائعَ إشعارٌ.
 */
class SellerIdentityReviewer
{
    /** أسباب الرفض الجاهزة في نموذج المراجعة. */
    public const REJECTION_REASONS = [
        'unclear' => 'الوثيقة غير واضحة أو مقصوصة.',
        'incomplete' => 'الوثيقة ناقصة أو الوجه الخلفي مطلوب.',
        'expired' => 'الوثيقة منتهية أو غير صالحة.',
        'mismatch' => 'بيانات الهوية لا تطابق بيانات المتجر/المالك.',
        'unreadable' => 'الملف غير قابل للقراءة؛ يرجى رفع صورة أو PDF أوضح.',
        'other' => '',
    ];

    public function approve(Request $request, SellerProfile $sellerProfile): SellerProfile
    {
        $this->abortIfSuspended($sellerProfile);
        $hasDocument = $sellerProfile->identity_document_path
            && Storage::disk('identity_documents')->exists($sellerProfile->identity_document_path);
        abort_if(! $hasDocument, 422, __('يجب استلام وثيقة هوية صالحة قبل اعتماد المتجر/الهوية.'));

        $validated = $request->validate([
            'internal_note' => ['nullable', 'string', 'max:500'],
        ]);

        $previousStatus = $sellerProfile->status;
        $sellerProfile->update([
            'status' => 'approved',
            'rejection_reason' => null,
            'identity_verified_at' => now(),
        ]);

        $this->record($request, $sellerProfile, 'approved', $previousStatus, null, $validated['internal_note'] ?? null);

        AppNotification::send(
            $sellerProfile->user_id,
            'seller_approved',
            'تم اعتماد هوية متجرك!',
            'تمت مراجعة الهوية واعتماد متجرك. يمكنك المتابعة بالبيع بثقة أكبر أمام العملاء.',
            route('seller.dashboard')
        );

        return $sellerProfile;
    }

    /**
     * يرفض الهوية أو يطلب إعادة إرسالها. يُرجع true إن كان بائعاً قديماً معتمداً بقي متجره نشطاً.
     *
     * @throws ValidationException
     */
    public function reject(Request $request, SellerProfile $sellerProfile): bool
    {
        $this->abortIfSuspended($sellerProfile);
        $validated = $request->validate([
            'reason' => ['nullable', 'string', 'max:255'],
            'reason_code' => ['nullable', 'string', 'max:64'],
            'internal_note' => ['nullable', 'string', 'max:500'],
        ]);
        $reason = trim((string) ($validated['reason'] ?? ''));
        if ($reason === '' && isset(self::REJECTION_REASONS[$validated['reason_code'] ?? ''])) {
            $reason = self::REJECTION_REASONS[$validated['reason_code']];
        }
        if ($reason === '') {
            throw ValidationException::withMessages(['reason' => 'اختر سبباً جاهزاً أو اكتب سبب طلب إعادة الإرسال.']);
        }

        $previousStatus = $sellerProfile->status;
        $legacyApproved = $sellerProfile->status === 'approved' && ! filled($sellerProfile->identity_verified_at);
        $sellerProfile->update([
            'status' => $legacyApproved ? 'approved' : 'rejected',
            'rejection_reason' => $reason,
            'identity_verified_at' => null,
        ]);

        $this->record($request, $sellerProfile, $legacyApproved ? 'reupload_requested' : 'rejected', $previousStatus, $reason, $validated['internal_note'] ?? null);

        AppNotification::send(
            $sellerProfile->user_id,
            'seller_rejected',
            'مطلوب إعادة إرسال وثيقة هوية المتجر',
            $reason.' يرجى رفع وثيقة واضحة من صفحة التحقق.',
            route('seller.identity-verification.create')
        );

        return $legacyApproved;
    }

    /** وثيقة الهوية (أمامي/خلفي) للمدير فقط: لا تُخزَّن في المتصفح ولا يُخمَّن نوعها. */
    public function documentResponse(Request $request, SellerProfile $sellerProfile): BinaryFileResponse
    {
        $side = $request->query('side', 'front');
        $path = $side === 'back' ? $sellerProfile->identity_document_back_path : $sellerProfile->identity_document_path;
        $disk = Storage::disk('identity_documents');
        abort_unless(
            in_array($side, ['front', 'back'], true)
                && $path
                && str_starts_with($path, 'seller-identities/')
                && $disk->exists($path),
            404
        );
        $mimeType = (string) ($disk->mimeType($path) ?: 'application/octet-stream');
        abort_unless(in_array($mimeType, ['image/jpeg', 'image/png', 'image/webp', 'application/pdf'], true), 404);
        $ext = $mimeType === 'application/pdf' ? 'pdf' : (pathinfo($path, PATHINFO_EXTENSION) ?: 'jpg');

        $response = response()->file($disk->path($path));
        $response->setPrivate();
        $response->headers->set('Content-Type', $mimeType);
        $response->headers->set('Content-Disposition', 'inline; filename="seller-identity-'.$side.'.'.$ext.'"');
        $response->headers->set('Cache-Control', 'private, no-store, max-age=0');
        $response->headers->set('X-Content-Type-Options', 'nosniff');

        return $response;
    }

    private function abortIfSuspended(SellerProfile $sellerProfile): void
    {
        abort_if($sellerProfile->isSuspended(), 409, __('المتجر موقوف. أعد تفعيله أولاً من صفحة البائعين، ثم راجع هويته.'));
    }

    private function record(Request $request, SellerProfile $sellerProfile, string $action, ?string $previousStatus, ?string $reason, ?string $internalNote): void
    {
        SellerIdentityReview::record($sellerProfile, $action, [
            'admin_id' => $request->user()?->id,
            'previous_status' => $previousStatus,
            'reason' => $reason,
            'internal_note' => $internalNote,
            'ip_address' => $request->ip(),
            'user_agent' => mb_substr((string) $request->userAgent(), 0, 500),
        ]);
    }
}
