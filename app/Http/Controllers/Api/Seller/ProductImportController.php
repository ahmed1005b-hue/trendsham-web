<?php

namespace App\Http\Controllers\Api\Seller;

use App\Http\Controllers\Controller;
use App\Http\Controllers\Seller\ProductImportController as WebProductImportController;
use App\Services\ProductImport\ProductImporter;
use App\Services\ProductImport\ProductImportFailed;
use DomainException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** إضافة منتجات كثيرة من ملف Excel — من التطبيق. */
class ProductImportController extends Controller
{
    public function __invoke(Request $request, ProductImporter $importer): JsonResponse
    {
        $vendor = $request->user()->sellerProfile;
        abort_unless($vendor?->isApproved(), 403, 'يجب اعتماد متجرك من الإدارة أولاً.');

        $validated = $request->validate(WebProductImportController::rules(), WebProductImportController::messages());

        try {
            $created = $importer->import($vendor, $request->file('file'), $validated['status']);
        } catch (ProductImportFailed $failed) {
            return response()->json(['message' => __($failed->getMessage()), 'errors' => ['rows' => $failed->shownErrors()]], 422);
        } catch (DomainException $problem) {
            return response()->json(['message' => __($problem->getMessage())], 422);
        }

        return response()->json([
            'created' => $created,
            'message' => $validated['status'] === 'active'
                ? __('تمت إضافة :count منتج، وهي بانتظار موافقة الإدارة. ضيف صورها من «تعديل».', ['count' => $created])
                : __('تمت إضافة :count منتج كمسودة. ضيف صورها من «تعديل» وبعدين انشرها.', ['count' => $created]),
        ], 201);
    }
}
