<?php

namespace App\Services;

use App\Models\AppNotification;
use App\Models\SellerProfile;
use App\Models\SellerSupportGrant;
use App\Models\StaffActivity;
use App\Models\User;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Routing\Route;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\PersonalAccessToken;

/**
 * «وضع الدعم»: البائع يأذن لفريق الدعم بفتح لوحة متجره لحل مشكلة.
 *
 * - لا مدة للإذن: يبقى حتى يُنهيه البائع، وعندها يُعاد الموظف إلى حسابه مع طلبه التالي.
 * - الموظف يعمل بجلسة البائع (لأن كل صفحات اللوحة تأخذ المتجر من الحساب الداخل)،
 *   وجلسته تحمل علامة الدعم: GuardSupportAccess يفحص الإذن مع كل طلب، ويسمح بصفحات المتجر
 *   في ALLOWED_ROUTES فقط، ويسجّل كل تغيير باسم الموظف.
 * - التطبيق: الموظف يأخذ توكناً محدود المدة على حساب البائع (TOKEN_NAME)، وGuardApiSupportAccess
 *   يفحصه بنفس القواعد مع مسارات ALLOWED_API_ROUTES. إنهاء البائع للإذن يحذف التوكن فوراً.
 * - ممنوع حتى مع الإذن: المحفظة والسحب وبيانات البنك، التحقق من الهوية، الحساب وكلمة السر،
 *   محادثات العملاء الخاصة، حذف المنتجات، وحجز مساحات العرض المدفوعة.
 */
class SellerSupportAccess
{
    public const SESSION_KEY = 'support_access';

    /**
     * صفحات لوحة البائع المتاحة لفريق الدعم، ووصف كل تغيير يُسجَّل فيها.
     * القيمة null: صفحة عرض لا تُسجَّل.
     *
     * @var array<string, string|null>
     */
    public const ALLOWED_ROUTES = [
        'seller.dashboard' => null,
        'seller.analytics' => null,
        'seller.products.index' => null,
        'seller.products.create' => null,
        'seller.products.edit' => null,
        'seller.products.store' => 'أضاف منتجاً',
        'seller.products.update' => 'عدّل المنتج',
        'seller.products.images.destroy' => 'حذف صورة من المنتج',
        'seller.products.images.setPrimary' => 'غيّر الصورة الرئيسية للمنتج',
        'seller.assistant.describe' => 'كتب وصف منتج بالمساعد الذكي',
        'seller.orders.index' => null,
        'seller.orders.show' => null,
        'seller.orders.label' => null,
        'seller.orders.updateStatus' => 'غيّر حالة الطلب',
        'seller.returns.index' => null,
        'seller.returns.show' => null,
        'seller.returns.approve' => 'وافق على الإرجاع',
        'seller.returns.reject' => 'رفض الإرجاع',
        'seller.returns.received' => 'أكّد استلام المرتجع',
        'seller.shipping.edit' => null,
        'seller.shipping.update' => 'عدّل إعدادات الشحن',
        'seller.store.edit' => null,
        'seller.store.update' => 'عدّل معلومات المتجر',
        'seller.coupons.index' => null,
        'seller.coupons.create' => null,
        'seller.coupons.show' => null,
        'seller.coupons.edit' => null,
        'seller.coupons.store' => 'أنشأ كوبوناً',
        'seller.coupons.update' => 'عدّل كوبوناً',
        'seller.coupons.toggle' => 'شغّل أو أوقف كوبوناً',
        'seller.coupons.destroy' => 'حذف كوبوناً',
        'seller.daily-deals.index' => null,
        'seller.daily-deals.create' => null,
        'seller.daily-deals.edit' => null,
        'seller.daily-deals.store' => 'أضاف عرضاً يومياً',
        'seller.daily-deals.update' => 'عدّل عرضاً يومياً',
        'seller.daily-deals.toggle' => 'شغّل أو أوقف عرضاً يومياً',
        'seller.daily-deals.destroy' => 'حذف عرضاً يومياً',
        'seller.stories.index' => null,
        'seller.stories.create' => null,
        'seller.stories.store' => 'نشر قصة',
        'seller.stories.destroy' => 'حذف قصة',
        'seller.questions.index' => null,
        'seller.questions.answer' => 'أجاب على سؤال عن منتج',
        'seller.showcases.index' => null,
        'seller.showcases.show' => null,
        'seller.showcases.create' => null,
        'seller.showcases.slots-availability' => null,
        'seller.showcases.preview-colors' => null,
    ];

    /**
     * صفحات بلا تسجيل دخول لكنها تقرأ بيانات الحساب الداخل الخاصة، فتُغلق في وضع الدعم.
     *
     * @var list<string>
     */
    public const PRIVATE_PUBLIC_ROUTES = ['assistant.'];

    /** اسم توكن «وضع الدعم» في التطبيق: يُنشأ على حساب البائع ويحمل الإذن والموظف والمتجر. */
    public const TOKEN_NAME = 'support-access';

    /**
     * مسارات API لوحة البائع المتاحة لفريق الدعم من التطبيق (نفس صفحات ALLOWED_ROUTES)، ووصف كل تغيير.
     * المفتاح: "METHOD uri" كما سُجّل المسار.
     *
     * @var array<string, string|null>
     */
    public const ALLOWED_API_ROUTES = [
        'GET api/v1/seller/dashboard' => null,
        'GET api/v1/seller/dashboard/analytics' => null,
        'GET api/v1/seller/product-options' => null,
        'GET api/v1/seller/products' => null,
        'GET api/v1/seller/low-stock' => null,
        'POST api/v1/seller/products' => 'أضاف منتجاً',
        'POST api/v1/seller/products/{product}' => 'عدّل المنتج',
        'PUT api/v1/seller/products/{product}/quick-stock' => 'عدّل المنتج',
        'DELETE api/v1/seller/products/{product}/images/{imageId}' => 'حذف صورة من المنتج',
        'POST api/v1/seller/products/{product}/images/{imageId}/primary' => 'غيّر الصورة الرئيسية للمنتج',
        'POST api/v1/seller/assistant/describe' => 'كتب وصف منتج بالمساعد الذكي',
        'GET api/v1/seller/orders' => null,
        'GET api/v1/seller/orders/{order}' => null,
        'GET api/v1/seller/orders/{order}/label' => null,
        'PUT api/v1/seller/orders/{order}/status' => 'غيّر حالة الطلب',
        'GET api/v1/seller/returns' => null,
        'GET api/v1/seller/returns/{returnRequest}' => null,
        'POST api/v1/seller/returns/{returnRequest}/approve' => 'وافق على الإرجاع',
        'POST api/v1/seller/returns/{returnRequest}/reject' => 'رفض الإرجاع',
        'POST api/v1/seller/returns/{returnRequest}/received' => 'أكّد استلام المرتجع',
        'GET api/v1/seller/shipping' => null,
        'PUT api/v1/seller/shipping' => 'عدّل إعدادات الشحن',
        'PUT api/v1/seller/store' => 'عدّل معلومات المتجر',
        'GET api/v1/seller/coupons' => null,
        'GET api/v1/seller/coupons/{campaign}' => null,
        'POST api/v1/seller/coupons' => 'أنشأ كوبوناً',
        'PUT api/v1/seller/coupons/{campaign}' => 'عدّل كوبوناً',
        'POST api/v1/seller/coupons/{campaign}/toggle' => 'شغّل أو أوقف كوبوناً',
        'DELETE api/v1/seller/coupons/{campaign}' => 'حذف كوبوناً',
        'GET api/v1/seller/daily-deals' => null,
        'POST api/v1/seller/daily-deals' => 'أضاف عرضاً يومياً',
        'PUT api/v1/seller/daily-deals/{deal}' => 'عدّل عرضاً يومياً',
        'POST api/v1/seller/daily-deals/{deal}/toggle' => 'شغّل أو أوقف عرضاً يومياً',
        'DELETE api/v1/seller/daily-deals/{deal}' => 'حذف عرضاً يومياً',
        'GET api/v1/seller/stories' => null,
        'POST api/v1/seller/stories' => 'نشر قصة',
        'DELETE api/v1/seller/stories/{story}' => 'حذف قصة',
        'GET api/v1/seller/questions' => null,
        'POST api/v1/seller/questions/{question}/answer' => 'أجاب على سؤال عن منتج',
        'GET api/v1/seller/showcase-slots' => null,
        'GET api/v1/seller/showcases' => null,
        'GET api/v1/seller/showcases/{showcase}' => null,
    ];

    /**
     * مسارات API بلا تسجيل دخول تقرأ بيانات الحساب الداخل الخاصة (المساعد الذكي)، فتُغلق في وضع الدعم.
     *
     * @var list<string>
     */
    public const PRIVATE_PUBLIC_API_PREFIXES = ['api/v1/chat'];

    /** مسارات API تُنهي «وضع الدعم» في التطبيق (الخروج من لوحة المتجر، أو تسجيل الخروج). */
    public const LEAVE_API_ROUTES = ['POST api/v1/support-access/leave', 'POST api/v1/auth/logout'];

    public function __construct(private StaffActivityLog $log) {}

    public function activeGrant(SellerProfile $store): ?SellerSupportGrant
    {
        return SellerSupportGrant::query()->active()
            ->where('seller_profile_id', $store->id)
            ->latest('id')
            ->first();
    }

    /** البائع يفتح متجره لفريق الدعم (لا يتكرر إن كان مفتوحاً). */
    public function grant(SellerProfile $store, User $seller): SellerSupportGrant
    {
        $grant = DB::transaction(function () use ($store, $seller) {
            SellerProfile::query()->whereKey($store->id)->lockForUpdate()->first();

            return $this->activeGrant($store) ?? SellerSupportGrant::create([
                'seller_profile_id' => $store->id,
                'granted_by' => $seller->id,
            ]);
        });

        if ($grant->wasRecentlyCreated) {
            $this->notifyTeam($store);
        }

        return $grant;
    }

    /** البائع يُنهي الإذن: يُغلق عند الموظف مع طلبه التالي. */
    public function revoke(SellerProfile $store, User $seller): void
    {
        SellerSupportGrant::query()->active()
            ->where('seller_profile_id', $store->id)
            ->update(['revoked_at' => now(), 'revoked_by' => $seller->id]);

        // التطبيق: يُغلق توكن الدعم فوراً (الموقع يُغلق مع الطلب التالي في GuardSupportAccess)
        $store->user?->tokens()->where('name', self::TOKEN_NAME)->delete();
    }

    public function canEnter(User $staff, SellerProfile $store): bool
    {
        return $staff->isPlatformStaff() && $staff->canWorkOn('support')
            && $store->user !== null && $this->activeGrant($store) !== null;
    }

    /** الموظف يفتح لوحة المتجر: يدخل بجلسة البائع وتحمل الجلسة علامة الدعم. */
    public function enter(Request $request, User $staff, SellerProfile $store): void
    {
        $grant = $this->activeGrant($store);
        abort_unless($grant !== null && $this->canEnter($staff, $store), 403, __('البائع لم يسمح بفتح لوحة متجره.'));

        $this->log->record($staff, 'store.enter', $store, ['store' => $store->store_name]);

        Auth::guard('web')->login($store->user);
        $request->session()->regenerate();
        $request->session()->put(self::SESSION_KEY, [
            'grant_id' => $grant->id,
            'staff_id' => $staff->id,
            'store_id' => $store->id,
        ]);
    }

    /**
     * علامة الدعم في الجلسة الحالية، أو null.
     *
     * @return array{grant_id: int, staff_id: int, store_id: int}|null
     */
    public function current(Request $request): ?array
    {
        if (! $request->hasSession()) {
            return null;
        }

        $support = $request->session()->get(self::SESSION_KEY);

        return is_array($support) ? $support : null;
    }

    /** هل ما زال الإذن قائماً، والموظف ما زال في فريق الدعم، والجلسة على حساب صاحب المتجر؟ */
    public function stillAllowed(Request $request, array $support): bool
    {
        return $this->stillAllowedFor($request->user()?->id, $support);
    }

    /**
     * التطبيق: الموظف يفتح لوحة المتجر بتوكن محدود المدة على حساب البائع، يحمل الإذن والموظف والمتجر.
     * GuardApiSupportAccess يفحصه مع كل طلب كما يفحص GuardSupportAccess جلسة الموقع.
     *
     * @return array{token: string, expires_at: Carbon}
     */
    public function enterApp(User $staff, SellerProfile $store): array
    {
        $grant = $this->activeGrant($store);
        abort_unless($grant !== null && $this->canEnter($staff, $store), 403, __('البائع لم يسمح بفتح لوحة متجره.'));

        $this->log->record($staff, 'store.enter', $store, ['store' => $store->store_name]);

        $expiresAt = now()->addMinutes(max(1, (int) config('session.lifetime', 120)));
        $token = $store->user->createToken(self::TOKEN_NAME, [
            self::TOKEN_NAME, 'grant:'.$grant->id, 'staff:'.$staff->id, 'store:'.$store->id,
        ], $expiresAt);

        return ['token' => $token->plainTextToken, 'expires_at' => $expiresAt];
    }

    /**
     * علامة الدعم في توكن التطبيق، أو null إن لم يكن توكن «وضع الدعم».
     *
     * @return array{grant_id: int, staff_id: int, store_id: int}|null
     */
    public function fromToken(PersonalAccessToken $token): ?array
    {
        if ($token->name !== self::TOKEN_NAME) {
            return null;
        }

        $support = ['grant_id' => 0, 'staff_id' => 0, 'store_id' => 0];
        foreach ((array) $token->abilities as $ability) {
            [$key, $id] = array_pad(explode(':', (string) $ability, 2), 2, '');
            if (array_key_exists($key.'_id', $support)) {
                $support[$key.'_id'] = (int) $id;
            }
        }

        return $support;
    }

    /** التطبيق: يخرج الموظف من لوحة المتجر (يُحذف التوكن ويُسجَّل الخروج). */
    public function leaveApp(PersonalAccessToken $token, array $support): void
    {
        $token->delete();

        $staff = User::query()->find($support['staff_id'] ?? 0);
        $store = SellerProfile::query()->find($support['store_id'] ?? 0);
        if ($staff !== null && $store !== null && $staff->isPlatformStaff()) {
            $this->log->record($staff, 'store.leave', $store, ['store' => $store->store_name]);
        }
    }

    /** هل مسار الـ API متاح لفريق الدعم داخل لوحة المتجر؟ مثل routeAllowed للموقع. */
    public function apiRouteAllowed(?Route $route): bool
    {
        if ($route === null) {
            return false;
        }

        if (array_key_exists($this->apiRouteKey($route), self::ALLOWED_API_ROUTES)) {
            return true;
        }

        if (collect(self::PRIVATE_PUBLIC_API_PREFIXES)->contains(fn (string $prefix) => str_starts_with($route->uri(), $prefix))) {
            return false;
        }

        return ! $this->needsLogin($route);
    }

    /** "METHOD uri" للمسار كما سُجّل (POST مع _method=PUT يبقى POST). */
    public function apiRouteKey(Route $route): string
    {
        return ($route->methods()[0] ?? '').' '.$route->uri();
    }

    /** @param  array{grant_id?: int, staff_id?: int, store_id?: int}  $support */
    private function stillAllowedFor(?int $userId, array $support): bool
    {
        $grant = SellerSupportGrant::query()->with('store')->find($support['grant_id'] ?? 0);
        $staff = User::query()->find($support['staff_id'] ?? 0);

        return $grant !== null && $grant->isActive()
            && $grant->seller_profile_id === ($support['store_id'] ?? null)
            && $grant->store !== null
            && $userId !== null && $userId === $grant->store->user_id
            && $staff !== null && $staff->isPlatformStaff() && $staff->canWorkOn('support');
    }

    /** نسخة التوكن من stillAllowed: التوكن على حساب صاحب المتجر نفسه. */
    public function tokenStillAllowed(PersonalAccessToken $token, array $support): bool
    {
        return $token->tokenable_type === (new User)->getMorphClass()
            && $this->stillAllowedFor((int) $token->tokenable_id, $support);
    }

    /**
     * الخروج من لوحة المتجر: يعود الموظف إلى حسابه (أو يُخرج تماماً إن لم يعد في الفريق).
     *
     * @return User|null الموظف بعد عودته إلى حسابه
     */
    public function leave(Request $request): ?User
    {
        $support = $this->current($request);
        $request->session()->forget(self::SESSION_KEY);

        $staff = User::query()->find($support['staff_id'] ?? 0);
        $store = SellerProfile::query()->find($support['store_id'] ?? 0);

        if ($staff !== null && $staff->isPlatformStaff()) {
            if ($store !== null) {
                $this->log->record($staff, 'store.leave', $store, ['store' => $store->store_name]);
            }
            Auth::guard('web')->login($staff);
            $request->session()->regenerate();

            return $staff;
        }

        Auth::guard('web')->logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return null;
    }

    /** هل الصفحة متاحة لفريق الدعم داخل لوحة المتجر؟ الصفحات العامة (بلا تسجيل دخول) متاحة دائماً. */
    public function routeAllowed(?Route $route): bool
    {
        if ($route === null) {
            return false;
        }

        $name = $route->getName();
        if ($name !== null && array_key_exists($name, self::ALLOWED_ROUTES)) {
            return true;
        }

        // صفحات عامة تعمل باسم الحساب الداخل: المساعد الذكي يجيب البائع عن رصيده ويحفظ محادثاته الخاصة
        if ($name !== null && collect(self::PRIVATE_PUBLIC_ROUTES)->contains(fn (string $prefix) => str_starts_with($name, $prefix))) {
            return false;
        }

        return ! $this->needsLogin($route);
    }

    private function needsLogin(Route $route): bool
    {
        return collect($route->gatherMiddleware())
            ->contains(fn ($middleware) => is_string($middleware)
                && ($middleware === 'auth' || str_starts_with($middleware, 'auth:') || str_starts_with($middleware, 'role:')));
    }

    /** يسجّل تغييراً قام به الموظف داخل لوحة المتجر (من الموقع أو التطبيق)، باسمه هو. */
    public function recordChange(Request $request, array $support): void
    {
        $route = $request->route();
        $what = $route === null ? null
            : (self::ALLOWED_ROUTES[$route->getName()] ?? self::ALLOWED_API_ROUTES[$this->apiRouteKey($route)] ?? null);
        $staff = User::query()->find($support['staff_id'] ?? 0);
        $store = SellerProfile::query()->find($support['store_id'] ?? 0);

        if ($what === null || $staff === null || $store === null) {
            return;
        }

        $this->log->record($staff, 'store.change', $store, [
            'store' => $store->store_name,
            'what' => $what,
            'item' => $this->itemName($request) ?? '',
        ]);
    }

    /**
     * ما فعله فريق الدعم في المتجر، للبائع (بلا أسماء الموظفين: الدعم «فريق» عند البائع).
     *
     * @return Collection<int, StaffActivity>
     */
    public function recentActions(SellerProfile $store, int $limit = 30): Collection
    {
        return StaffActivity::query()
            ->where('subject_type', 'store')
            ->where('subject_id', $store->id)
            ->latest('created_at')
            ->latest('id')
            ->limit($limit)
            ->get();
    }

    /** وصف السطر للبائع بلغته، مثل: «عدّل المنتج «قميص»». */
    public function describeForSeller(StaffActivity $activity): string
    {
        $properties = $activity->properties ?? [];

        return match ($activity->action) {
            'store.enter' => __('فتح فريق الدعم لوحة متجرك'),
            'store.leave' => __('خرج فريق الدعم من لوحة متجرك'),
            default => trim(__((string) ($properties['what'] ?? '')).(($properties['item'] ?? '') !== '' ? ' «'.$properties['item'].'»' : '')),
        };
    }

    private function itemName(Request $request): ?string
    {
        foreach (['product', 'order', 'returnRequest', 'campaign'] as $parameter) {
            $value = $request->route($parameter);
            if (! $value instanceof Model) {
                continue;
            }

            $attributes = $value->getAttributes();
            $name = $attributes['name'] ?? $attributes['order_number'] ?? $attributes['number'] ?? $attributes['title'] ?? null;

            return is_scalar($name) ? mb_substr((string) $name, 0, 120) : null;
        }

        return null;
    }

    private function notifyTeam(SellerProfile $store): void
    {
        foreach (app(SellerSupportTeam::class)->members() as $member) {
            AppNotification::send(
                $member->id,
                'staff_message',
                __('متجر :store سمح لفريق الدعم بفتح لوحته', ['store' => $store->store_name]),
                __('افتح لوحة المتجر من صفحة دعم البائعين لحل المشكلة.'),
                route($member->isAdmin() ? 'admin.support.index' : 'employee.support.index')
            );
        }
    }
}
