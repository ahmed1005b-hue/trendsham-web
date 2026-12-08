<?php

namespace App\Http\Controllers\Seller;

use App\Http\Controllers\Controller;
use App\Services\ProductImport\ProductImporter;
use App\Services\ProductImport\ProductImportFailed;
use App\Services\ProductImport\SpreadsheetWriter;
use DomainException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/** إضافة منتجات كثيرة دفعة واحدة من ملف Excel. */
class ProductImportController extends Controller
{
    /** @return array<string, list<string>> */
    public static function rules(): array
    {
        return [
            'file' => ['required', 'file', 'extensions:xlsx,csv', 'max:5120'],
            'status' => ['required', 'in:draft,active'],
        ];
    }

    /** @return array<string, string> */
    public static function messages(): array
    {
        return [
            'file.required' => __('اختار ملف Excel فيه المنتجات.'),
            'file.extensions' => __('الملف لازم يكون Excel (xlsx) أو CSV.'),
            'file.max' => __('حجم الملف أكبر من 5 ميغا. قسّمه لكذا ملف.'),
        ];
    }

    public function create(Request $request): View
    {
        $this->ensureApprovedSeller($request);

        return view('seller.products.import', ['maxRows' => ProductImporter::MAX_ROWS]);
    }

    public function store(Request $request, ProductImporter $importer): RedirectResponse
    {
        $this->ensureApprovedSeller($request);
        $validated = $request->validate(self::rules(), self::messages());

        try {
            $created = $importer->import($request->user()->sellerProfile, $request->file('file'), $validated['status']);
        } catch (ProductImportFailed $failed) {
            return back()->with('error', __($failed->getMessage()))->with('import_errors', $failed->shownErrors());
        } catch (DomainException $problem) {
            return back()->with('error', __($problem->getMessage()));
        }

        $message = $validated['status'] === 'active'
            ? __('تمت إضافة :count منتج، وهي بانتظار موافقة الإدارة. ضيف صورها من «تعديل».', ['count' => $created])
            : __('تمت إضافة :count منتج كمسودة. ضيف صورها من «تعديل» وبعدين انشرها.', ['count' => $created]);

        return redirect()->route('seller.products.index')->with('success', $message);
    }

    /** قالب Excel فارغ بالأعمدة الصحيحة، مع ورقة للأقسام وورقة مثال. متاح بلا تسجيل دخول (ما فيه إلا أسماء الأقسام العامة). */
    public function template(SpreadsheetWriter $writer): BinaryFileResponse
    {
        $required = ['name', 'category', 'price', 'stock_quantity'];
        $header = [];
        foreach (ProductImporter::COLUMNS as $key => $title) {
            $header[] = __($title).(in_array($key, $required, true) ? ' *' : '');
        }

        $paths = ProductImporter::categoryPaths();
        $categories = [[__('القسم')], ...array_map(fn (string $path): array => [$path], $paths)];
        // قسم يناسب منتج المثال إن وُجد، وإلا أول قسم
        $exampleCategory = fn (array $words): string => collect($paths)->first(fn (string $path): bool => Str::contains($path, $words, true)) ?? ($paths[0] ?? '');

        $example = [
            $header,
            [__('قميص قطن رجالي'), $exampleCategory(['رجالي', 'Men', 'Erkek']), 150000, 180000, 12, 'SH-001', 0.3, __('قميص قطن 100%، مريح للصيف.')],
            [__('كاسة قهوة سيراميك'), $exampleCategory(['مطبخ', 'منزل', 'Kitchen', 'Home', 'Mutfak', 'Ev']), 25000, '', 40, '', 0.4, ''],
        ];

        $path = tempnam(sys_get_temp_dir(), 'tsimport');
        $writer->write($path, [
            __('المنتجات') => [$header],
            __('الأقسام') => $categories,
            __('مثال') => $example,
        ], app()->getLocale() === 'ar');

        return response()->download($path, 'trendsham-products.xlsx', [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        ])->deleteFileAfterSend();
    }

    private function ensureApprovedSeller(Request $request): void
    {
        abort_unless(
            $request->user()->sellerProfile?->isApproved(),
            403,
            'يجب اعتماد متجرك من الإدارة أولاً قبل إضافة منتجات.'
        );
    }
}
