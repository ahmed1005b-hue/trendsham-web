<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\PlatformSetting;
use App\Models\Product;
use App\Models\SellerProfile;
use App\Models\User;
use App\Services\UsdPricing;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/** السعر بالدولار: البائع يكتب بالدولار، والزبون يرى ليرة محسوبة من سعر الدولار عند المدير. */
class UsdPricingTest extends TestCase
{
    use RefreshDatabase;

    private User $seller;

    private SellerProfile $store;

    private Category $category;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seller = User::factory()->create(['role' => 'seller', 'status' => 'active']);
        $this->store = SellerProfile::create([
            'user_id' => $this->seller->id, 'store_name' => 'Nova', 'status' => 'approved', 'identity_verified_at' => now(),
        ]);
        $this->category = Category::create(['name' => 'مطبخ', 'slug' => 'kitchen']);
    }

    private function setRate(?int $rate): void
    {
        PlatformSetting::current()->update(['usd_rate' => $rate]);
    }

    /** @return array<string, mixed> */
    private function form(array $extra = []): array
    {
        return [
            'category_id' => $this->category->id, 'name' => 'خلاط', 'sku' => 'MX-1', 'price' => '12.5', 'compare_at_price' => '15',
            'stock_quantity' => 3, 'status' => 'draft', 'price_currency' => 'USD', ...$extra,
        ];
    }

    private function product(int $usdCents, int $sypMinor): Product
    {
        return Product::create([
            'vendor_id' => $this->store->id, 'category_id' => $this->category->id, 'name' => 'p'.$usdCents, 'slug' => 'p-'.$usdCents,
            'sku' => 'P-'.$usdCents, 'price' => $sypMinor, 'usd_price' => $usdCents, 'stock_quantity' => 1, 'status' => 'active',
        ]);
    }

    public function test_conversion_rounds_to_a_clean_lira_price(): void
    {
        $this->assertSame(15000000, UsdPricing::toSyp(1000, 15000));   // 10 $ = 150,000 ل.س
        $this->assertSame(18800000, UsdPricing::toSyp(1253, 15000));   // 187,950 → 188,000 ل.س
        $this->assertSame(16500, UsdPricing::toSyp(150, 110));         // 1.5 $ بسعر 110 = 165 ل.س
        $this->assertSame(100, UsdPricing::toSyp(1, 1));               // لا يقل عن 1 ل.س
    }

    public function test_seller_prices_a_product_in_dollars_on_the_website(): void
    {
        $this->setRate(15000);

        $this->actingAs($this->seller)->get(route('seller.products.create'))
            ->assertOk()->assertSee('data-price-currency', false)->assertSee('data-rate="15000"', false);

        $this->actingAs($this->seller)->post(route('seller.products.store'), $this->form())
            ->assertSessionHasNoErrors()->assertRedirect(route('seller.products.index'));

        $product = Product::where('sku', 'MX-1')->firstOrFail();
        $this->assertSame(1250, (int) $product->usd_price);
        $this->assertSame(1500, (int) $product->usd_compare_at_price);
        $this->assertSame(18750000, (int) $product->price);              // 12.5 $ × 15000 = 187,500 ل.س
        $this->assertSame(22500000, (int) $product->compare_at_price);

        $this->get(route('seller.products.index'))->assertSee('$12.5', false);
        $this->get(route('seller.products.edit', $product))->assertSee('value="12.5"', false)
            ->assertSee('<option value="USD" selected', false);

        // الرجوع لليرة يمسح سعر الدولار
        $this->put(route('seller.products.update', $product), $this->form(['price_currency' => 'SYP', 'price' => 200000, 'compare_at_price' => '']))
            ->assertSessionHasNoErrors();
        $product->refresh();
        $this->assertNull($product->usd_price);
        $this->assertSame(20000000, (int) $product->price);
    }

    public function test_dollar_prices_are_refused_until_the_admin_sets_a_rate(): void
    {
        $this->actingAs($this->seller)->get(route('seller.products.create'))->assertDontSee('data-price-currency', false);

        $this->post(route('seller.products.store'), $this->form())->assertSessionHasErrors('price_currency');
        $this->assertSame(0, Product::count());
    }

    public function test_changing_the_rate_reprices_only_dollar_products(): void
    {
        $this->setRate(10000);
        $usd = $this->product(1000, 10000000);
        $lira = Product::create([
            'vendor_id' => $this->store->id, 'category_id' => $this->category->id, 'name' => 'ليرة', 'slug' => 'lira',
            'sku' => 'L-1', 'price' => 5000000, 'stock_quantity' => 1, 'status' => 'active',
        ]);
        $admin = User::factory()->create(['role' => 'admin']);

        $this->actingAs($admin)->get(route('admin.settings.edit'))->assertOk()->assertSee('data-usd-rate', false);
        $this->put(route('admin.settings.update'), ['commission_rate' => 10, 'story_fee' => 0, 'usd_rate' => 15000])
            ->assertSessionHasNoErrors();

        $this->assertSame(15000000, (int) $usd->fresh()->price);
        $this->assertSame(5000000, (int) $lira->fresh()->price);
        $this->assertSame(15000, (int) PlatformSetting::current()->usd_rate);
    }

    public function test_app_prices_in_dollars_and_reads_the_rate(): void
    {
        Sanctum::actingAs($this->seller);

        $this->getJson('/api/v1/seller/products/usd-rate')->assertOk()->assertJsonPath('usd_rate', null);
        $this->setRate(15000);
        $this->getJson('/api/v1/seller/products/usd-rate')->assertJsonPath('usd_rate', 15000);

        $this->postJson('/api/v1/seller/products', $this->form(['price' => 10, 'compare_at_price' => null]))
            ->assertCreated()
            ->assertJsonPath('data.usd_price', 10)
            ->assertJsonPath('data.price', 150000);

        $this->postJson('/api/v1/seller/products', $this->form(['sku' => 'MX-2', 'price' => 0]))
            ->assertStatus(422)->assertJsonValidationErrors('price');
    }

    public function test_staff_price_edit_turns_a_dollar_product_into_lira(): void
    {
        $this->setRate(10000);
        $product = $this->product(1000, 10000000);
        $staff = User::factory()->create(['role' => 'employee', 'employee_status' => 'approved', 'status' => 'active']);
        $form = ['name' => $product->name, 'category_id' => $this->category->id, 'stock_quantity' => 1];

        // نفس السعر: يبقى بالدولار
        $this->actingAs($staff)->put(route('employee.products.update', $product), [...$form, 'price' => 100000])->assertSessionHasNoErrors();
        $this->assertSame(1000, (int) $product->fresh()->usd_price);

        $this->put(route('employee.products.update', $product), [...$form, 'price' => 90000])->assertSessionHasNoErrors();
        $this->assertNull($product->fresh()->usd_price);
        $this->assertSame(9000000, (int) $product->fresh()->price);
    }

    public function test_admin_app_reads_and_saves_the_rate(): void
    {
        $this->product(200, 1);
        Sanctum::actingAs(User::factory()->create(['role' => 'admin']));

        $this->putJson('/api/v1/admin/settings', ['commission_rate' => 10, 'story_fee' => 0, 'usd_rate' => 12000])->assertOk();

        $this->getJson('/api/v1/admin/settings')->assertJsonPath('usd_rate', 12000)->assertJsonPath('usd_products_count', 1);
        $this->assertSame(2400000, (int) Product::sole()->price);
    }
}
