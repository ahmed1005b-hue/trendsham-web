<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\Product;
use App\Models\SellerProfile;
use App\Models\User;
use App\Services\ProductImport\SpreadsheetReader;
use App\Services\ProductImport\SpreadsheetWriter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class ProductImportTest extends TestCase
{
    use RefreshDatabase;

    private const HEADER = ['اسم المنتج *', 'القسم *', 'السعر *', 'السعر قبل الخصم', 'الكمية *', 'رمز المنتج', 'الوزن (كغ)', 'الوصف'];

    private User $seller;

    private SellerProfile $store;

    private Category $shirts;

    private Category $kitchen;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seller = User::factory()->create(['role' => 'seller', 'status' => 'active']);
        $this->store = SellerProfile::create([
            'user_id' => $this->seller->id, 'store_name' => 'Nova Store', 'status' => 'approved', 'identity_verified_at' => now(),
        ]);
        $men = Category::create(['name' => 'رجالي', 'slug' => 'men']);
        $women = Category::create(['name' => 'نسائي', 'slug' => 'women']);
        $this->shirts = Category::create(['name' => 'قمصان', 'slug' => 'men-shirts', 'parent_id' => $men->id]);
        Category::create(['name' => 'قمصان', 'slug' => 'women-shirts', 'parent_id' => $women->id]);
        $this->kitchen = Category::create(['name' => 'مطبخ', 'slug' => 'kitchen']);
    }

    /** @param  list<list<string|int|float>>  $rows */
    private function xlsx(array $rows): UploadedFile
    {
        $path = tempnam(sys_get_temp_dir(), 'tstest');
        app(SpreadsheetWriter::class)->write($path, ['المنتجات' => $rows], true);

        return new UploadedFile($path, 'products.xlsx', null, null, true);
    }

    public function test_template_lists_the_columns_and_reads_back(): void
    {
        $response = $this->get(route('products.import-template'));

        $response->assertOk();
        $path = $response->getFile()->getPathname();
        $rows = app(SpreadsheetReader::class)->read($path, 'xlsx');

        $this->assertSame(self::HEADER, $rows[0]);
        $this->assertCount(1, $rows);
    }

    public function test_seller_adds_many_products_from_excel(): void
    {
        $file = $this->xlsx([
            self::HEADER,
            ['قميص كتان', 'رجالي / قمصان', '150,000', '180000', 12, 'SH-1', 0.3, 'قميص صيفي'],
            ['', '', '', '', '', '', '', ''],
            ['كاسة قهوة', 'مطبخ', '٢٥٠٠٠', '', '40', '', '', ''],
        ]);

        $response = $this->actingAs($this->seller)->post(route('seller.products.import.store'), ['file' => $file, 'status' => 'draft']);

        $response->assertRedirect(route('seller.products.index'))->assertSessionHas('success');
        $this->assertSame(2, Product::count());

        $shirt = Product::where('sku', 'SH-1')->firstOrFail();
        $this->assertSame($this->store->id, $shirt->vendor_id);
        $this->assertSame($this->shirts->id, $shirt->category_id);
        $this->assertSame(15000000, (int) $shirt->price);
        $this->assertSame(18000000, (int) $shirt->compare_at_price);
        $this->assertSame(300, (int) $shirt->weight_grams);
        $this->assertSame('draft', $shirt->status);
        $this->assertNull($shirt->admin_approved_at);
        $this->assertSame(12, (int) $shirt->inventoryMovements()->sum('quantity_change'));

        $cup = Product::where('name', 'كاسة قهوة')->firstOrFail();
        $this->assertSame($this->kitchen->id, $cup->category_id);
        $this->assertSame(2500000, (int) $cup->price);
        $this->assertStringStartsWith('TS-', $cup->sku);
    }

    public function test_csv_with_english_headers_is_accepted(): void
    {
        $csv = "\xEF\xBB\xBFName;Category;Price;Quantity\nCoffee cup;مطبخ;25000;5\n";
        $file = UploadedFile::fake()->createWithContent('products.csv', $csv);

        $this->actingAs($this->seller)
            ->post(route('seller.products.import.store'), ['file' => $file, 'status' => 'active'])
            ->assertSessionHas('success');

        $product = Product::sole();
        $this->assertSame('Coffee cup', $product->name);
        $this->assertSame('active', $product->status);
        $this->assertNull($product->admin_approved_at);
    }

    public function test_a_bad_row_adds_nothing_and_names_the_rows(): void
    {
        Product::create([
            'vendor_id' => $this->store->id, 'category_id' => $this->kitchen->id, 'name' => 'قديم', 'slug' => 'old',
            'sku' => 'TAKEN', 'price' => 100, 'stock_quantity' => 1, 'status' => 'draft',
        ]);

        $file = $this->xlsx([
            self::HEADER,
            ['قميص', 'قمصان', 1000, '', 1, 'A-1', '', ''],
            ['صحن', 'أحذية', 1000, '', 1, 'A-2', '', ''],
            ['كاسة', 'مطبخ', 1000, 5000, 1, 'A-2', '', ''],
            ['طنجرة', 'مطبخ', 1000, '', 1, 'TAKEN', '', ''],
            ['ملعقة', 'مطبخ', 1000, '', 3, '', '', ''],
        ]);

        $response = $this->actingAs($this->seller)->from(route('seller.products.import'))
            ->post(route('seller.products.import.store'), ['file' => $file, 'status' => 'draft']);

        $response->assertRedirect(route('seller.products.import'))->assertSessionHas('error');
        $errors = implode("\n", session('import_errors'));
        $this->assertStringContainsString('الصف 2:', $errors);   // قسم «قمصان» موجود مرتين
        $this->assertStringContainsString('الصف 3:', $errors);   // قسم غير موجود
        $this->assertStringContainsString('الصف 4:', $errors);   // سعر قبل الخصم أكتر من الضعف + رمز مكرر
        $this->assertStringContainsString('الصف 5:', $errors);   // رمز مستعمل
        $this->assertStringNotContainsString('الصف 6:', $errors);
        $this->assertSame(1, Product::count());

        $this->get(route('seller.products.import'))->assertSee('الصف 3:', false);
    }

    public function test_missing_required_columns_are_named(): void
    {
        $file = $this->xlsx([['اسم المنتج', 'السعر'], ['قميص', 1000]]);

        $this->actingAs($this->seller)->post(route('seller.products.import.store'), ['file' => $file, 'status' => 'draft'])
            ->assertSessionHas('error', fn (string $message): bool => str_contains($message, 'القسم') && str_contains($message, 'الكمية'));
        $this->assertSame(0, Product::count());
    }

    public function test_app_imports_and_reports_row_errors(): void
    {
        Sanctum::actingAs($this->seller);

        $this->postJson('/api/v1/seller/products/import', [
            'file' => $this->xlsx([self::HEADER, ['كاسة', 'مطبخ', 1000, '', 2, '', '', '']]),
            'status' => 'draft',
        ])->assertCreated()->assertJsonPath('created', 1);

        $this->postJson('/api/v1/seller/products/import', [
            'file' => $this->xlsx([self::HEADER, ['كاسة', 'مطبخ', 0, '', 2, '', '', '']]),
            'status' => 'draft',
        ])->assertStatus(422)->assertJsonCount(1, 'errors.rows');

        $this->postJson('/api/v1/seller/products/import', [
            'file' => UploadedFile::fake()->create('products.pdf', 10),
            'status' => 'draft',
        ])->assertStatus(422)->assertJsonValidationErrors('file');

        $this->assertSame(1, Product::count());
    }

    public function test_store_waiting_for_approval_cannot_import(): void
    {
        $this->store->update(['status' => 'pending']);

        $this->actingAs($this->seller)->get(route('seller.products.import'))->assertForbidden();
        Sanctum::actingAs($this->seller);
        $this->postJson('/api/v1/seller/products/import', [
            'file' => $this->xlsx([self::HEADER]), 'status' => 'draft',
        ])->assertForbidden();
    }
}
