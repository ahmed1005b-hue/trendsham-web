<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\SellerProfile;
use App\Models\User;
use App\Services\SellerAccountService;
use App\Services\SellerIdentityReviewer;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class SellerController extends Controller
{
    public function employees()
    {
        return view('admin.employees.index', [
            'employees' => User::where('role', 'employee')
                ->where('employee_status', 'pending')
                ->latest()
                ->paginate(20),
            'team' => User::where('role', 'employee')->where('employee_status', 'approved')->orderBy('first_name')->get(),
            'sections' => User::EMPLOYEE_SECTIONS,
        ]);
    }

    /** يحدد المدير أقسام لوحة الموظف التي يعمل فيها هذا الموظف. */
    public function updateEmployeePermissions(Request $request, User $user): RedirectResponse
    {
        abort_unless($user->isEmployee(), 404);
        $validated = $request->validate([
            'sections' => ['required', 'array', 'min:1'],
            'sections.*' => [Rule::in(array_keys(User::EMPLOYEE_SECTIONS))],
        ], ['sections.required' => __('اختر قسماً واحداً على الأقل.')]);

        $user->assignEmployeeSections($request->user(), $validated['sections']);

        return back()->with('success', __('تم حفظ أقسام الموظف :name.', ['name' => $user->name]));
    }

    public function approveEmployee(User $user)
    {
        abort_unless($user->role === 'employee' && $user->employee_status === 'pending', 404);
        // يبدأ بلا أقسام حتى يختارها المدير من صفحة الفريق
        $user->forceFill(['employee_status' => 'approved', 'status' => 'active', 'employee_permissions' => []])->save();

        return back()->with('success', 'تمت الموافقة على حساب الموظف.');
    }

    public function rejectEmployee(User $user)
    {
        abort_unless($user->role === 'employee' && $user->employee_status === 'pending', 404);
        $user->update(['employee_status' => 'rejected', 'status' => 'suspended']);

        return back()->with('success', 'تم رفض طلب الموظف.');
    }

    /** يُخرج المدير موظفاً معتمداً من الفريق: يُوقف حسابه ويُخرجه من كل أجهزته. */
    public function removeEmployee(Request $request, User $user): RedirectResponse
    {
        abort_unless($user->isEmployee() && $user->employee_status === 'approved', 404);
        $user->removeFromTeam($request->user());

        return back()->with('success', __('أُخرج :name من الفريق وأُوقف حسابه.', ['name' => $user->name]));
    }

    public function index()
    {
        return view('admin.sellers.index', [
            'sellers' => SellerProfile::with('user')->whereIn('status', ['approved', 'suspended'])->orderByRaw("status = 'suspended' desc")->latest()->get(),
        ]);
    }

    public function updateCommission(Request $request, SellerProfile $sellerProfile)
    {
        $validated = $request->validate([
            'commission_rate' => ['nullable', 'integer', 'min:0', 'max:100'],
        ]);

        $sellerProfile->update(['commission_rate' => $validated['commission_rate'] ?? null]);

        return back()->with('success', 'تم تحديث نسبة عمولة البائع.');
    }

    public function identityDocument(Request $request, SellerProfile $sellerProfile, SellerIdentityReviewer $reviewer)
    {
        return $reviewer->documentResponse($request, $sellerProfile);
    }

    public function destroy(SellerProfile $sellerProfile)
    {
        try {
            app(SellerAccountService::class)->delete($sellerProfile);
        } catch (\DomainException $e) {
            return back()->with('error', $e->getMessage());
        }

        return redirect()->route('admin.sellers.index')->with('success', 'تم حذف البائع.');
    }

    /** إيقاف المتجر: بديل آمن للحذف، تبقى المحفظة والطلبات والسجلات. */
    public function suspend(Request $request, SellerProfile $sellerProfile)
    {
        $validated = $request->validate(['reason' => ['required', 'string', 'max:500']], ['reason.required' => 'اكتب سبب الإيقاف ليظهر للبائع.']);

        try {
            app(SellerAccountService::class)->suspend($sellerProfile, $validated['reason']);
        } catch (\DomainException $e) {
            return back()->with('error', $e->getMessage());
        }

        return back()->with('success', "تم إيقاف متجر {$sellerProfile->store_name}. منتجاته مخفية عن الزوار، وسجلاته محفوظة.");
    }

    public function unsuspend(SellerProfile $sellerProfile)
    {
        try {
            app(SellerAccountService::class)->unsuspend($sellerProfile);
        } catch (\DomainException $e) {
            return back()->with('error', $e->getMessage());
        }

        return back()->with('success', "تمت إعادة تفعيل متجر {$sellerProfile->store_name}.");
    }
}
