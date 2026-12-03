<?php

namespace App\Shipping;

use App\Models\Shipment;
use App\Models\User;
use App\Services\ImageUploadService;
use DomainException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;

/**
 * إثبات التسليم، ليُحسم خلاف "ما وصلني الطلب":
 *  - رمز استلام من 4 أرقام يراه الزبون وحده في صفحة طلبه، ويعطيه لمن يسلّمه الطرد.
 *  - أو صورة الطرد عند التسليم.
 * البائع الذي يوصل بنفسه (أو يسلّم من محله) لا يسجّل "تم التسليم" إلا بأحدهما.
 * تسليم شركة الشحن يسجّله فريق المنصة: يُحفظ "staff" ومن سجّله.
 */
class DeliveryProof
{
    public const CODE = 'code';

    public const PHOTO = 'photo';

    public const STAFF = 'staff';

    public const LABELS = [
        self::CODE => 'أعطى الزبون رمز الاستلام',
        self::PHOTO => 'صورة الطرد عند التسليم',
        self::STAFF => 'سجّله فريق المنصة',
    ];

    /** محاولات الرمز الخاطئ قبل أن يُطلب تصوير الطرد بدلاً منه. */
    private const MAX_CODE_ATTEMPTS = 5;

    private const PHOTO_DISK = 'local';

    public function __construct(private readonly ImageUploadService $images) {}

    /** رمز الاستلام (يُنشأ أول مرة يُطلب). */
    public function codeFor(Shipment $parcel): string
    {
        if (! $parcel->delivery_code) {
            $parcel->forceFill(['delivery_code' => (string) random_int(1000, 9999)])->save();
        }

        return $parcel->delivery_code;
    }

    /** يظهر الرمز للزبون منذ تجهيز الطرد حتى تسليمه. */
    public function showsCode(Shipment $parcel): bool
    {
        return in_array($parcel->status, ['processing', 'shipped', 'in_transit'], true);
    }

    /**
     * يتحقق من الرمز أو يحفظ الصورة، ويرجع ما يُحفظ على الطرد عند التسليم.
     *
     * @return array{delivery_proof: string, delivery_photo_path: string|null, delivered_by: int}
     *
     * @throws DomainException برسالة للبائع
     */
    public function collect(Shipment $parcel, User $by, ?string $code, ?UploadedFile $photo): array
    {
        $code = preg_replace('/\D/', '', (string) $code);

        if ($code !== '') {
            $key = 'delivery-code:'.$parcel->id;
            if (RateLimiter::tooManyAttempts($key, self::MAX_CODE_ATTEMPTS)) {
                throw new DomainException(__('جرّبت الرمز كثير. صوّر الطرد عند التسليم بدلاً من الرمز.'));
            }
            if (! hash_equals($this->codeFor($parcel), $code)) {
                RateLimiter::hit($key, 3600);

                throw new DomainException(__('رمز الاستلام غير صحيح. اطلبه من الزبون من جديد، أو صوّر الطرد.'));
            }
            RateLimiter::clear($key);

            return ['delivery_proof' => self::CODE, 'delivery_photo_path' => null, 'delivered_by' => $by->id];
        }

        if ($photo !== null) {
            $path = $this->images->store($photo, 'delivery-proofs', self::PHOTO_DISK);
            if ($path === null) {
                throw new DomainException(__('الصورة غير صالحة. صوّر الطرد من جديد.'));
            }

            return ['delivery_proof' => self::PHOTO, 'delivery_photo_path' => $path, 'delivered_by' => $by->id];
        }

        throw new DomainException(__('لإثبات التسليم: اكتب رمز الاستلام اللي مع الزبون، أو صوّر الطرد عند التسليم.'));
    }

    /** صورة محفوظة لتسليم لم يتم (فشل تغيير الحالة بعد الحفظ). */
    public function discard(array $proof): void
    {
        if (! empty($proof['delivery_photo_path'])) {
            Storage::disk(self::PHOTO_DISK)->delete($proof['delivery_photo_path']);
        }
    }

    /** رابط مؤقت لصورة التسليم (لمن يحق له رؤية الطلب). */
    public function photoUrl(Shipment $parcel): ?string
    {
        return $parcel->delivery_photo_path
            ? URL::temporarySignedRoute('shipments.delivery-photo', now()->addMinutes(30), ['shipment' => $parcel->id])
            : null;
    }

    /**
     * @return array{method: string, label: string, photo_url: string|null, at: string|null}|null
     */
    public function summary(Shipment $parcel): ?array
    {
        if ($parcel->status !== 'delivered' || ! $parcel->delivery_proof) {
            return null;
        }

        return [
            'method' => $parcel->delivery_proof,
            'label' => __(self::LABELS[$parcel->delivery_proof] ?? $parcel->delivery_proof),
            'photo_url' => $this->photoUrl($parcel),
            'at' => $parcel->delivered_at?->toIso8601String(),
        ];
    }

    public static function photoPath(Shipment $parcel): ?string
    {
        return $parcel->delivery_photo_path && Storage::disk(self::PHOTO_DISK)->exists($parcel->delivery_photo_path)
            ? Storage::disk(self::PHOTO_DISK)->path($parcel->delivery_photo_path)
            : null;
    }
}
