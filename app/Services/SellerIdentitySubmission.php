<?php

namespace App\Services;

use App\Models\SellerIdentityReview;
use App\Models\SellerProfile;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Throwable;

/**
 * إرسال وثيقة هوية المتجر للمراجعة (صفحة التوثيق في الموقع، وطلب البائع ورفع الوثيقة في التطبيق):
 *  - الوثيقة تُحفظ على قرص خاص، والقديمة تُحذف بعد الحفظ فقط، والجديدة تُحذف إن فشل الحفظ.
 *  - البائع القديم المعتمد بلا هوية موثّقة يبقى نشطاً أثناء المراجعة؛ غيره يعود «قيد المراجعة».
 *  - الحساب العادي يصير بائعاً، ولا يتغيّر دور المدير أو الموظف.
 *  - كل إرسال يُسجَّل في سجل المراجعات.
 */
class SellerIdentitySubmission
{
    /** قواعد ملفات الوثيقة ونوعها. */
    public static function documentRules(): array
    {
        return [
            'identity_type' => ['nullable', 'in:national_id,passport,residence,commercial_register'],
            'identity_number' => ['nullable', 'string', 'max:64'],
            'identity_document' => ['required', 'file', 'mimes:jpg,jpeg,png,webp,pdf', 'max:5120'],
            'identity_document_back' => ['nullable', 'file', 'mimes:jpg,jpeg,png,webp,pdf', 'max:5120'],
        ];
    }

    /** قواعد طلب التوثيق كاملاً: بيانات المتجر مع الوثيقة. */
    public static function applicationRules(): array
    {
        return [
            'store_name' => ['required', 'string', 'max:255'],
            'store_description' => ['nullable', 'string', 'max:5000'],
            'commercial_register' => ['nullable', 'string', 'max:255'],
            ...self::documentRules(),
        ];
    }

    public static function messages(): array
    {
        return [
            'identity_document.required' => 'يرجى رفع وثيقة الهوية (الوجه الأمامي).',
            'identity_document.mimes' => 'الوثيقة يجب أن تكون صورة JPG/PNG/WEBP أو ملف PDF.',
            'identity_document_back.mimes' => 'الوجه الخلفي يجب أن يكون صورة JPG/PNG/WEBP أو ملف PDF.',
        ];
    }

    public static function suspendedMessage(): string
    {
        return __('متجرك موقوف من الإدارة، فلا يمكن إرسال وثيقة هوية الآن. تواصل مع الدعم لإعادة تفعيله.');
    }

    public static function isVerified(?SellerProfile $profile): bool
    {
        return $profile?->status === 'approved' && filled($profile->identity_verified_at);
    }

    /**
     * يحفظ الوثيقة وبيانات المتجر ويرسلها للمراجعة.
     *
     * @param  array<string, mixed>  $attributes  بيانات المتجر/الهوية التي يرسلها هذا النموذج
     * @return array{profile: ?SellerProfile, legacy: bool}
     */
    public function submit(Request $request, User $user, ?SellerProfile $profile, array $attributes): array
    {
        $previousStatus = $profile?->status;
        $approvedLegacy = $profile?->status === 'approved' && ! filled($profile->identity_verified_at);

        $disk = Storage::disk('identity_documents');
        $oldFront = $profile?->identity_document_path;
        $oldBack = $profile?->identity_document_back_path;
        $frontPath = $request->file('identity_document')->store('seller-identities', 'identity_documents');
        $backPath = $request->hasFile('identity_document_back')
            ? $request->file('identity_document_back')->store('seller-identities', 'identity_documents')
            : $oldBack;

        try {
            DB::transaction(function () use ($user, $profile, $attributes, $frontPath, $backPath, $approvedLegacy): void {
                $attributes += [
                    'identity_document_path' => $frontPath,
                    'identity_document_back_path' => $backPath,
                    'identity_document_submitted_at' => now(),
                    'identity_verified_at' => null,
                    'status' => $approvedLegacy ? 'approved' : 'pending',
                    'rejection_reason' => null,
                ];

                if ($profile) {
                    $profile->update($attributes);
                } else {
                    $user->sellerProfile()->create($attributes);
                }

                if (! in_array($user->role, ['seller', 'admin', 'employee'], true)) {
                    $user->update(['role' => 'seller']);
                }
            });
        } catch (Throwable $exception) {
            $disk->delete($frontPath);
            if ($request->hasFile('identity_document_back') && $backPath) {
                $disk->delete($backPath);
            }
            throw $exception;
        }

        if ($oldFront && $oldFront !== $frontPath) {
            $disk->delete($oldFront);
        }
        if ($request->hasFile('identity_document_back') && $oldBack && $oldBack !== $backPath) {
            $disk->delete($oldBack);
        }

        $profile = $user->fresh()->sellerProfile()->with('user')->first();
        if ($profile) {
            SellerIdentityReview::record($profile, $approvedLegacy ? 'legacy_resubmitted' : 'submitted', [
                'previous_status' => $previousStatus,
                'reason' => null,
                'ip_address' => $request->ip(),
                'user_agent' => mb_substr((string) $request->userAgent(), 0, 500),
            ]);
        }

        return ['profile' => $profile, 'legacy' => $approvedLegacy];
    }
}
