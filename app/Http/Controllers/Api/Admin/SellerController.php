<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Http\Resources\SellerProfileResource;
use App\Http\Resources\WalletTransactionResource;
use App\Models\OrderItem;
use App\Models\SellerProfile;
use App\Models\User;
use App\Models\WalletTransaction;
use App\Services\SellerAccountService;
use App\Services\SellerIdentityReviewer;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class SellerController extends Controller
{
    public function employees()
    {
        return response()->json(
            User::where('role', 'employee')
                ->where('employee_status', 'pending')
                ->latest()
                ->paginate(20)
                ->through(fn ($user) => [
                    'id' => $user->id,
                    'name' => $user->name,
                    'email' => $user->email,
                    'phone' => $user->phone,
                    'created_at' => $user->created_at,
                ])
        );
    }

    /** الموظفون المعتمدون وأقسام كل واحد (نفس صفحة الموقع). */
    public function team(): JsonResponse
    {
        return response()->json([
            'data' => User::where('role', 'employee')->where('employee_status', 'approved')->orderBy('first_name')->get()
                ->map(fn (User $user) => [
                    'id' => $user->id,
                    'name' => $user->name,
                    'phone' => $user->phone,
                    'email' => $user->email,
                    'sections' => $user->employeeSections(),
                ])->values(),
            'sections' => collect(User::EMPLOYEE_SECTIONS)
                ->map(fn (string $label, string $value) => ['value' => $value, 'label' => __($label)])
                ->values(),
        ]);
    }

    public function updateEmployeePermissions(Request $request, User $user): JsonResponse
    {
        abort_unless($user->isEmployee(), 404);
        $validated = $request->validate([
            'sections' => ['required', 'array', 'min:1'],
            'sections.*' => [Rule::in(array_keys(User::EMPLOYEE_SECTIONS))],
        ], ['sections.required' => __('اختر قسماً واحداً على الأقل.')]);

        $user->assignEmployeeSections($request->user(), $validated['sections']);

        return response()->json([
            'message' => __('تم حفظ أقسام الموظف :name.', ['name' => $user->name]),
            'sections' => $user->employeeSections(),
        ]);
    }

    public function approveEmployee(User $user)
    {
        abort_unless($user->role === 'employee' && $user->employee_status === 'pending', 404);
        // يبدأ بلا أقسام حتى يختارها المدير من صفحة الفريق
        $user->forceFill(['employee_status' => 'approved', 'status' => 'active', 'employee_permissions' => []])->save();

        return response()->json(['message' => 'تمت الموافقة على حساب الموظف.']);
    }

    public function rejectEmployee(User $user)
    {
        abort_unless($user->role === 'employee' && $user->employee_status === 'pending', 404);
        $user->update(['employee_status' => 'rejected', 'status' => 'suspended']);

        return response()->json(['message' => 'تم رفض طلب الموظف.']);
    }

    /** يُخرج المدير موظفاً معتمداً من الفريق: يُوقف حسابه ويُخرجه من كل أجهزته. */
    public function removeEmployee(Request $request, User $user): JsonResponse
    {
        abort_unless($user->isEmployee() && $user->employee_status === 'approved', 404);
        $user->removeFromTeam($request->user());

        return response()->json(['message' => __('أُخرج :name من الفريق وأُوقف حسابه.', ['name' => $user->name])]);
    }

    public function index(Request $request)
    {
        $status = $request->get('status', 'pending');

        $sellers = SellerProfile::with('user');
        if ($status === 'identity_review') {
            $sellers->whereNotNull('identity_document_path')->whereNull('identity_verified_at');
            $sellers->when($request->filled('q'), function ($q) use ($request) {
                $term = $request->string('q');
                $q->where(function ($inner) use ($term) {
                    $inner->where('store_name', 'like', "%{$term}%")
                        ->orWhere('identity_number', 'like', "%{$term}%")
                        ->orWhereHas('user', fn ($u) => $u->where(function ($user) use ($term) {
                            $user->where('first_name', 'like', "%{$term}%")
                                ->orWhere('last_name', 'like', "%{$term}%")
                                ->orWhereRaw("CONCAT(COALESCE(first_name,''),' ',COALESCE(last_name,'')) LIKE ?", ["%{$term}%"])
                                ->orWhere('phone', 'like', "%{$term}%")
                                ->orWhere('email', 'like', "%{$term}%");
                        }));
                });
            });
            $sellers->when($request->filled('identity_type'), fn ($q) => $q->where('identity_type', $request->string('identity_type')));
            $sellers->when($request->string('has_back') === 'yes', fn ($q) => $q->whereNotNull('identity_document_back_path'));
            $sellers->when($request->string('has_back') === 'no', fn ($q) => $q->whereNull('identity_document_back_path'));
            $sellers->when($request->filled('submitted_from'), fn ($q) => $q->whereDate('identity_document_submitted_at', '>=', $request->string('submitted_from')));
            $sellers->when($request->filled('submitted_to'), fn ($q) => $q->whereDate('identity_document_submitted_at', '<=', $request->string('submitted_to')));
            $sellers->latest('identity_document_submitted_at');
        } else {
            $sellers->when($status !== 'all', fn ($q) => $q->where('status', $status))->latest();
        }

        return SellerProfileResource::collection($sellers->paginate(20));
    }

    public function approve(Request $request, SellerProfile $sellerProfile, SellerIdentityReviewer $reviewer)
    {
        return new SellerProfileResource($reviewer->approve($request, $sellerProfile)->fresh());
    }

    public function identityDocument(Request $request, SellerProfile $sellerProfile, SellerIdentityReviewer $reviewer)
    {
        return $reviewer->documentResponse($request, $sellerProfile);
    }

    public function reject(Request $request, SellerProfile $sellerProfile, SellerIdentityReviewer $reviewer)
    {
        $reviewer->reject($request, $sellerProfile);

        return new SellerProfileResource($sellerProfile->fresh());
    }

    public function updateCommission(Request $request, SellerProfile $sellerProfile)
    {
        $validated = $request->validate(['commission_rate' => ['nullable', 'integer', 'min:0', 'max:100']]);

        $sellerProfile->update(['commission_rate' => $validated['commission_rate'] ?? null]);

        return new SellerProfileResource($sellerProfile);
    }

    public function walletStatement(SellerProfile $sellerProfile)
    {
        $wallet = $sellerProfile->wallet;
        $transactions = WalletTransaction::query()
            ->when(
                $wallet,
                fn ($query) => $query->where('wallet_id', $wallet->id),
                fn ($query) => $query->whereKey(0)
            )
            ->latest()
            ->paginate(20);
        $transactionResponse = WalletTransactionResource::collection($transactions)
            ->response()
            ->getData(true);

        return response()->json([
            'balance' => ($wallet?->balance ?? 0) / 100,
            'pending_withdrawals' => $sellerProfile->withdrawalRequests()
                ->where('status', 'pending')
                ->sum('amount') / 100,
            'transactions' => $transactionResponse,
        ]);
    }

    public function updateStatus(Request $request, $id)
    {
        $request->validate([
            'status' => 'required|string|in:processing,shipped,delivered,cancelled',
        ]);

        $orderItem = OrderItem::findOrFail($id);
        $orderItem->update([
            'order_status' => $request->status,
        ]);

        return response()->json([
            'message' => 'تم تحديث حالة الطلب بنجاح',
            'data' => $orderItem,
        ]);
    }

    public function destroy(SellerProfile $sellerProfile)
    {
        try {
            app(SellerAccountService::class)->delete($sellerProfile);
        } catch (\DomainException $e) {
            return response()->json(['message' => $e->getMessage(), 'code' => 'has_financial_history'], 422);
        }

        return response()->json(['message' => 'تم حذف البائع.']);
    }

    /** إيقاف المتجر: بديل آمن للحذف، تبقى المحفظة والطلبات والسجلات. */
    public function suspend(Request $request, SellerProfile $sellerProfile)
    {
        $validated = $request->validate(['reason' => ['required', 'string', 'max:500']], ['reason.required' => 'اكتب سبب الإيقاف ليظهر للبائع.']);

        try {
            app(SellerAccountService::class)->suspend($sellerProfile, $validated['reason']);
        } catch (\DomainException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json(['message' => 'تم إيقاف المتجر.', 'status' => 'suspended']);
    }

    public function unsuspend(SellerProfile $sellerProfile)
    {
        try {
            app(SellerAccountService::class)->unsuspend($sellerProfile);
        } catch (\DomainException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json(['message' => 'تمت إعادة تفعيل المتجر.', 'status' => 'approved']);
    }
}
