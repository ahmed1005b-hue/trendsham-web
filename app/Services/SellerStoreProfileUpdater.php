<?php

namespace App\Services;

use App\Models\SellerProfile;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * تعديل بيانات المتجر من لوحة البائع (الموقع والتطبيق) بنفس القواعد:
 *  - جدول الدوام يصل JSON نصاً من النموذج أو مصفوفة من التطبيق.
 *  - واتساب رقم أو رابط http/https، وإنستغرام رابط http/https فقط.
 *  - الشعار والغلاف يُعاد رسمهما (ImageUploadService)، والقديم يُحذف بعد الحفظ فقط.
 */
class SellerStoreProfileUpdater
{
    public function __construct(private readonly ImageUploadService $imageUploadService) {}

    /** @return array<string, mixed> */
    public static function rules(): array
    {
        return [
            'store_name' => ['required', 'string', 'max:255'],
            'store_description' => ['nullable', 'string', 'max:2000'],
            'store_contact_phone' => ['nullable', 'string', 'max:32', 'regex:/^\+?[0-9\s().-]{6,32}$/'],
            'store_whatsapp' => ['nullable', 'string', 'max:2048', function ($attribute, $value, $fail) {
                if (preg_match('/^\+?[0-9\s().-]{6,32}$/', $value)) {
                    return;
                }
                $scheme = strtolower((string) parse_url($value, PHP_URL_SCHEME));
                if (! in_array($scheme, ['http', 'https'], true) || ! filter_var($value, FILTER_VALIDATE_URL)) {
                    $fail('أدخل رقم واتساب أو رابطاً آمناً يبدأ بـ http أو https.');
                }
            }],
            'store_instagram' => ['nullable', 'string', 'max:2048', function ($attribute, $value, $fail) {
                $scheme = strtolower((string) parse_url($value, PHP_URL_SCHEME));
                if (! in_array($scheme, ['http', 'https'], true) || ! filter_var($value, FILTER_VALIDATE_URL)) {
                    $fail('أدخل رابطاً آمناً يبدأ بـ http أو https.');
                }
            }],
            'business_hours' => ['nullable', 'string', 'max:2000'],
            'business_hours_schedule' => ['nullable', 'array'],
            'business_hours_schedule.timezone' => ['nullable', 'timezone'],
            'business_hours_schedule.days' => ['required_with:business_hours_schedule', 'array:mon,tue,wed,thu,fri,sat,sun'],
            'business_hours_schedule.days.*' => ['array'],
            'business_hours_schedule.days.*.*.open' => ['required', 'date_format:H:i'],
            'business_hours_schedule.days.*.*.close' => ['required', 'date_format:H:i'],
            'shipping_policy' => ['nullable', 'string', 'max:4000'],
            'dropoff_center_id' => ['sometimes', 'nullable', Rule::exists('shipping_centers', 'id')->where('is_active', true)],
            'courier_pickup' => ['sometimes', 'boolean'],
            'return_policy' => ['nullable', 'string', 'max:4000'],
            'commercial_register' => ['nullable', 'string', 'max:255'],
            'store_logo' => ImageUploadService::validationRules(false),
            'store_banner' => ImageUploadService::validationRules(false),
        ];
    }

    /**
     * يتحقق ويحفظ. صورة غير صالحة ترمي خطأ تحقق على حقلها (الموقع يرجع للنموذج، والتطبيق 422).
     *
     * @throws ValidationException
     */
    public function update(Request $request, SellerProfile $vendor): SellerProfile
    {
        $this->decodeSchedule($request);
        $validated = $request->validate(self::rules());

        $newPaths = [];
        foreach (['store_logo', 'store_banner'] as $field) {
            if (! $request->hasFile($field)) {
                unset($validated[$field]);

                continue;
            }

            $path = $this->imageUploadService->store($request->file($field), 'stores');
            if ($path === null) {
                foreach ($newPaths as $newPath) {
                    Storage::disk('public')->delete($newPath);
                }

                throw ValidationException::withMessages([$field => 'الملف المرفوع ليس صورة صالحة، جرّب صورة أخرى.']);
            }

            $newPaths[] = $path;
            $validated[$field] = $path;
        }

        $oldPaths = array_filter([
            $request->hasFile('store_logo') ? $vendor->store_logo : null,
            $request->hasFile('store_banner') ? $vendor->store_banner : null,
        ]);
        $vendor->update($validated);
        foreach ($oldPaths as $oldPath) {
            Storage::disk('public')->delete($oldPath);
        }

        return $vendor;
    }

    /** جدول الدوام من نموذج الموقع يصل نص JSON؛ نصّ فارغ = بلا جدول، ونصّ غير صالح يبقى ليرفضه التحقق. */
    private function decodeSchedule(Request $request): void
    {
        $rawSchedule = $request->input('business_hours_schedule');
        if (! is_string($rawSchedule)) {
            return;
        }

        $decodedSchedule = trim($rawSchedule) === '' ? null : json_decode($rawSchedule, true);
        $request->merge([
            'business_hours_schedule' => $decodedSchedule === null
                ? (trim($rawSchedule) === '' ? null : $rawSchedule)
                : $decodedSchedule,
        ]);
    }
}
