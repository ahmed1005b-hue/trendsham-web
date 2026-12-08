<?php

namespace App\Services\ProductImport;

use App\Models\Category;
use App\Models\Product;
use App\Models\SellerProfile;
use DomainException;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;

/**
 * يضيف منتجات كثيرة دفعة واحدة من ملف Excel أو CSV.
 * الكل أو لا شيء: إن كان في أي صف خطأ لا يُضاف أي منتج، ويرجع البائع بقائمة الأخطاء مع رقم الصف.
 */
class ProductImporter
{
    public const MAX_ROWS = 500;

    /** الأعمدة بالعربية كما تظهر في القالب؛ الترجمات والأسماء الإنكليزية تُقبل أيضاً. */
    public const COLUMNS = [
        'name' => 'اسم المنتج',
        'category' => 'القسم',
        'price' => 'السعر',
        'compare_at_price' => 'السعر قبل الخصم',
        'stock_quantity' => 'الكمية',
        'sku' => 'رمز المنتج',
        'weight_kg' => 'الوزن (كغ)',
        'description' => 'الوصف',
    ];

    private const REQUIRED = ['name', 'category', 'price', 'stock_quantity'];

    private const ENGLISH_ALIASES = [
        'name' => ['name', 'product name', 'product', 'title'],
        'category' => ['category'],
        'price' => ['price'],
        'compare_at_price' => ['compare at price', 'old price', 'price before discount'],
        'stock_quantity' => ['quantity', 'stock', 'qty', 'stock quantity'],
        'sku' => ['sku', 'code', 'product code'],
        'weight_kg' => ['weight', 'weight kg'],
        'description' => ['description'],
    ];

    /** @var array<string, list<int>>|null */
    private ?array $categoryIndex = null;

    public function __construct(private readonly SpreadsheetReader $reader) {}

    /**
     * @return int عدد المنتجات المضافة
     *
     * @throws ProductImportFailed عند وجود أخطاء بالصفوف
     * @throws DomainException عندما لا يُقرأ الملف أصلاً
     */
    public function import(SellerProfile $vendor, UploadedFile $file, string $status): int
    {
        $rows = $this->reader->read($file->getRealPath(), $file->getClientOriginalExtension());
        $rows = array_values(array_filter($rows, fn (array $row): bool => implode('', $row) !== ''));
        if ($rows === []) {
            throw new DomainException('الملف فاضي. عبّي المنتجات تحت سطر العناوين.');
        }

        $columns = $this->mapHeader(array_shift($rows));
        if ($rows === []) {
            throw new DomainException('الملف فيه العناوين بس. عبّي المنتجات تحت سطر العناوين.');
        }
        if (count($rows) > self::MAX_ROWS) {
            throw new DomainException(__('أكتر شي :max منتج بالملف الواحد. قسّم الملف لكذا ملف.', ['max' => self::MAX_ROWS]));
        }

        $products = [];
        $errors = [];
        $skusInFile = [];
        foreach ($rows as $index => $cells) {
            $line = $index + 2; // رقم الصف كما يراه البائع في Excel (بعد سطر العناوين)
            $data = [];
            foreach ($columns as $key => $position) {
                $data[$key] = trim((string) ($cells[$position] ?? ''));
            }

            [$product, $rowErrors] = $this->validateRow($data);
            if ($product !== null && $product['sku'] !== '') {
                $skuKey = mb_strtolower($product['sku']);
                if (isset($skusInFile[$skuKey])) {
                    $rowErrors[] = __('رمز المنتج مكرر بالملف (نفس رمز الصف :row).', ['row' => $skusInFile[$skuKey]]);
                }
                $skusInFile[$skuKey] = $line;
            }

            foreach ($rowErrors as $message) {
                $errors[] = __('الصف :row: :message', ['row' => $line, 'message' => $message]);
            }
            if ($product !== null) {
                $products[] = $product;
            }
        }

        if ($errors !== []) {
            throw new ProductImportFailed($errors);
        }

        DB::transaction(function () use ($vendor, $products, $status): void {
            foreach ($products as $data) {
                $product = $vendor->products()->create([
                    'category_id' => $data['category_id'],
                    'name' => $data['name'],
                    'description' => $data['description'] !== '' ? $data['description'] : null,
                    'sku' => $data['sku'] !== '' ? $data['sku'] : $this->newSku(),
                    'slug' => Str::slug($data['name']).'-'.Str::random(6),
                    'price' => (int) round($data['price'] * 100),
                    'compare_at_price' => $data['compare_at_price'] !== null ? (int) round($data['compare_at_price'] * 100) : null,
                    'stock_quantity' => $data['stock_quantity'],
                    'weight_grams' => Product::gramsFromKg($data['weight_kg']),
                    'status' => $status,
                ]);

                if ($product->stock_quantity > 0) {
                    $product->inventoryMovements()->create([
                        'quantity_change' => $product->stock_quantity,
                        'reason' => 'restock',
                        'quantity_after' => $product->stock_quantity,
                        'note' => 'رصيد افتتاحي من ملف Excel',
                    ]);
                }
            }
        });

        return count($products);
    }

    /**
     * @param  list<string>  $header
     * @return array<string, int> المفتاح => رقم العمود
     */
    private function mapHeader(array $header): array
    {
        $aliases = [];
        foreach (self::COLUMNS as $key => $arabic) {
            $names = [$arabic, __($arabic, [], 'en'), __($arabic, [], 'tr'), ...self::ENGLISH_ALIASES[$key]];
            foreach ($names as $name) {
                $aliases[$this->normalizeHeader($name)] = $key;
            }
        }

        $columns = [];
        foreach ($header as $position => $title) {
            $key = $aliases[$this->normalizeHeader($title)] ?? null;
            if ($key !== null && ! isset($columns[$key])) {
                $columns[$key] = $position;
            }
        }

        $missing = array_diff(self::REQUIRED, array_keys($columns));
        if ($missing !== []) {
            throw new DomainException(__('ما لقينا هالأعمدة بأول سطر بالملف: :columns. نزّل القالب وعبّي المنتجات فيه.', [
                'columns' => implode('، ', array_map(fn (string $key): string => __(self::COLUMNS[$key]), $missing)),
            ]));
        }

        return $columns;
    }

    private function normalizeHeader(string $title): string
    {
        $title = mb_strtolower(trim($title));
        $title = preg_replace('/\(.*?\)|[*:_\-]/u', ' ', $title) ?? $title;
        $title = str_replace(['أ', 'إ', 'آ', 'ة'], ['ا', 'ا', 'ا', 'ه'], $title);

        return trim(preg_replace('/\s+/u', ' ', $title) ?? $title);
    }

    /**
     * @param  array<string, string>  $data
     * @return array{0: array<string, mixed>|null, 1: list<string>}
     */
    private function validateRow(array $data): array
    {
        $input = [
            'name' => $data['name'] ?? '',
            'category' => $data['category'] ?? '',
            'price' => $this->number($data['price'] ?? ''),
            'compare_at_price' => $this->number($data['compare_at_price'] ?? ''),
            'stock_quantity' => $this->number($data['stock_quantity'] ?? ''),
            'sku' => $data['sku'] ?? '',
            'weight_kg' => $this->number($data['weight_kg'] ?? ''),
            'description' => $data['description'] ?? '',
        ];

        $validator = Validator::make($input, [
            'name' => ['required', 'string', 'max:255'],
            'category' => ['required'],
            ...Product::priceRules(Request::create('/', 'POST', $input)),
            'stock_quantity' => ['required', 'integer', 'min:0', 'max:1000000'],
            'sku' => ['nullable', 'string', 'max:100', 'unique:products,sku'],
            'weight_kg' => ['nullable', 'numeric', 'min:0', 'max:1000'],
            'description' => ['nullable', 'string', 'max:20000'],
        ], [
            ...Product::priceMessages(),
            'sku.unique' => __('رمز المنتج مستعمل لمنتج تاني. غيّره أو اتركه فاضي ومنعطيه رمز تلقائي.'),
        ], [
            'name' => __('اسم المنتج'),
            'category' => __('القسم'),
            'price' => __('السعر'),
            'compare_at_price' => __('السعر قبل الخصم'),
            'stock_quantity' => __('الكمية'),
            'sku' => __('رمز المنتج'),
            'weight_kg' => __('الوزن (كغ)'),
            'description' => __('الوصف'),
        ]);

        $errors = $validator->errors()->all();
        $categoryId = null;
        if ($input['category'] !== '') {
            $matches = $this->categoryIndex()[$this->normalizeCategory($input['category'])] ?? [];
            $matches = array_values(array_unique($matches));
            if ($matches === []) {
                $errors[] = __('ما في قسم اسمه «:name». شوف ورقة «الأقسام» بالقالب.', ['name' => $input['category']]);
            } elseif (count($matches) > 1) {
                $errors[] = __('في أكتر من قسم اسمه «:name». اكتب القسم الرئيسي كمان، مثل «القسم الرئيسي / :name».', ['name' => $input['category']]);
            } else {
                $categoryId = $matches[0];
            }
        }

        if ($errors !== [] || $categoryId === null) {
            return [null, $errors];
        }

        return [[
            'name' => $input['name'],
            'category_id' => $categoryId,
            'price' => (float) $input['price'],
            'compare_at_price' => $input['compare_at_price'] !== '' ? (float) $input['compare_at_price'] : null,
            'stock_quantity' => (int) $input['stock_quantity'],
            'sku' => $input['sku'],
            'weight_kg' => $input['weight_kg'] !== '' ? $input['weight_kg'] : null,
            'description' => $input['description'],
        ], []];
    }

    /** "١٬٥٠٠ ل.س" أو "1,500" → "1500" */
    private function number(string $value): string
    {
        $value = strtr($value, [
            '٠' => '0', '١' => '1', '٢' => '2', '٣' => '3', '٤' => '4',
            '٥' => '5', '٦' => '6', '٧' => '7', '٨' => '8', '٩' => '9',
            '٫' => '.', '٬' => '', ',' => '', '،' => '',
        ]);
        $value = preg_replace('/[^0-9.\-]/u', '', $value) ?? '';

        return $value;
    }

    /** @return array<string, list<int>> */
    private function categoryIndex(): array
    {
        if ($this->categoryIndex !== null) {
            return $this->categoryIndex;
        }

        $categories = Category::active()->with('parent')->get();
        $index = [];
        foreach ($categories as $category) {
            $names = array_unique([
                (string) $category->name,
                $category->translatedName('en'),
                $category->translatedName('tr'),
            ]);
            $parentNames = $category->parent ? array_unique([
                (string) $category->parent->name,
                $category->parent->translatedName('en'),
                $category->parent->translatedName('tr'),
            ]) : [];

            foreach ($names as $name) {
                $index[$this->normalizeCategory($name)][] = $category->id;
                foreach ($parentNames as $parentName) {
                    $index[$this->normalizeCategory($parentName.'/'.$name)][] = $category->id;
                }
            }
        }

        return $this->categoryIndex = $index;
    }

    private function normalizeCategory(string $name): string
    {
        $name = mb_strtolower(trim($name));
        $name = str_replace(['أ', 'إ', 'آ', 'ة', '>', '\\', '»'], ['ا', 'ا', 'ا', 'ه', '/', '/', '/'], $name);
        $name = preg_replace('/\s*\/\s*/u', '/', $name) ?? $name;

        return preg_replace('/\s+/u', ' ', $name) ?? $name;
    }

    private function newSku(): string
    {
        do {
            $sku = 'TS-'.strtoupper(Str::random(8));
        } while (Product::withTrashed()->where('sku', $sku)->exists());

        return $sku;
    }

    /**
     * صفوف ورقة «الأقسام» في القالب: القسم الرئيسي ثم «الرئيسي / الفرعي».
     *
     * @return list<string>
     */
    public static function categoryPaths(): array
    {
        $roots = Category::active()->roots()->with(['children' => fn ($q) => $q->active()->orderBy('name')])->orderBy('name')->get();
        $paths = [];
        foreach ($roots as $root) {
            $paths[] = $root->translatedName();
            foreach ($root->children as $child) {
                $paths[] = $root->translatedName().' / '.$child->translatedName();
            }
        }

        return $paths;
    }
}
