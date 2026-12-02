<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\SellerProfile;
use App\Models\User;
use App\Returns\Models\ReturnRequest;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\Concerns\FindsUntranslatedArabic;
use Tests\TestCase;

class SizeAdvisorTest extends TestCase
{
    use FindsUntranslatedArabic, RefreshDatabase;

    private SellerProfile $store;

    private Category $category;

    private Product $shirt;

    protected function setUp(): void
    {
        parent::setUp();

        $seller = User::factory()->create(['role' => 'seller', 'status' => 'active', 'first_name' => 'Nora', 'last_name' => 'Store']);
        $this->store = SellerProfile::create([
            'user_id' => $seller->id, 'store_name' => 'Nova Store', 'status' => 'approved', 'identity_verified_at' => now(),
        ]);
        $this->category = Category::create(['name' => 'Shirts', 'slug' => 'shirts']);
        $this->shirt = $this->product('Blue Shirt', ['S', 'M', 'L', 'XL', 'XXL']);
    }

    /** @param  list<string>  $sizes */
    private function product(string $name, array $sizes): Product
    {
        $product = Product::create([
            'vendor_id' => $this->store->id, 'category_id' => $this->category->id,
            'name' => $name, 'description' => 'A shirt.', 'slug' => Str::slug($name).'-'.Str::random(4), 'sku' => 'SKU-'.Str::random(6),
            'price' => 10000, 'stock_quantity' => 50, 'status' => 'active', 'admin_approved_at' => now(),
        ]);
        foreach ($sizes as $size) {
            ProductVariant::create(['product_id' => $product->id, 'size' => $size, 'sku' => 'V-'.Str::random(8), 'stock_quantity' => 10, 'is_active' => true]);
        }

        return $product;
    }

    private function customer(array $attributes = []): User
    {
        return User::factory()->create(['role' => 'customer', 'status' => 'active', 'first_name' => 'Sam', 'last_name' => 'Lee', ...$attributes]);
    }

    /** قطعة مسلّمة بمقاس، ومع مرتجع بسبب اختياري. */
    private function bought(User $customer, Product $product, string $size, ?string $returnReason = null): void
    {
        $variant = $product->variants()->where('size', $size)->firstOrFail();
        $order = Order::create([
            'order_number' => 'TS-'.Str::upper(Str::random(10)),
            'user_id' => $customer->id, 'status' => 'delivered', 'payment_status' => 'paid',
            'subtotal' => 10000, 'shipping_fee' => 0, 'discount_amount' => 0, 'total' => 10000,
            'shipping_name' => 'Sam Lee', 'shipping_phone' => '0999999999', 'shipping_address' => 'Damascus',
        ]);
        $item = OrderItem::create([
            'order_id' => $order->id, 'product_id' => $product->id, 'variant_id' => $variant->id, 'vendor_id' => $this->store->id,
            'product_name' => $product->name, 'unit_price' => 10000, 'quantity' => 1, 'subtotal' => 10000,
        ]);

        if ($returnReason !== null) {
            $request = ReturnRequest::create([
                'number' => 'RT-'.Str::upper(Str::random(10)),
                'order_id' => $order->id, 'user_id' => $customer->id, 'seller_profile_id' => $this->store->id,
                'status' => 'requested', 'reason' => $returnReason, 'description' => 'Size',
                'refund_amount' => 10000, 'shipping_refund' => 0, 'respond_by' => now()->addDays(3),
            ]);
            $request->items()->create([
                'order_item_id' => $item->id, 'quantity' => 1, 'refund_amount' => 10000, 'seller_reversal' => 0, 'commission_reversal' => 0,
            ]);
        }
    }

    private function advice(User $customer, ?Product $product = null): array
    {
        return $this->actingAs($customer, 'sanctum')
            ->getJson('/api/v1/products/'.($product ?? $this->shirt)->id)
            ->assertOk()
            ->json('data.size_advice') ?? $this->fail('no size_advice');
    }

    public function test_guests_are_asked_to_log_in_and_customers_for_their_measurements(): void
    {
        $this->getJson('/api/v1/products/'.$this->shirt->id)->assertOk()->assertJsonPath('data.size_advice.status', 'login');

        $this->assertSame('needs_measurements', $this->advice($this->customer())['status']);
    }

    public function test_items_without_letter_sizes_get_no_advice(): void
    {
        $shoes = $this->product('Running Shoes', ['40', '41', '42']);

        $this->actingAs($this->customer(['height_cm' => 178, 'weight_kg' => 75]), 'sanctum')
            ->getJson('/api/v1/products/'.$shoes->id)
            ->assertOk()
            ->assertJsonMissingPath('data.size_advice');
    }

    public function test_saving_measurements_from_the_app_returns_the_size_at_once(): void
    {
        $customer = $this->customer(['gender' => 'male']);

        $this->actingAs($customer, 'sanctum')
            ->putJson('/api/v1/profile/measurements', ['height_cm' => 178, 'weight_kg' => 75, 'product_id' => $this->shirt->id])
            ->assertOk()
            ->assertJsonPath('height_cm', 178)
            ->assertJsonPath('size_advice.status', 'ok')
            ->assertJsonPath('size_advice.size', 'L');

        $this->putJson('/api/v1/profile/measurements', ['height_cm' => 20, 'weight_kg' => 75])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('height_cm');
    }

    public function test_body_size_depends_on_gender_and_height(): void
    {
        $this->assertSame('M', $this->advice($this->customer(['gender' => 'female', 'height_cm' => 165, 'weight_kg' => 58]))['size']);
        $this->assertSame('XL', $this->advice($this->customer(['gender' => 'male', 'height_cm' => 192, 'weight_kg' => 80]))['size']);
        $this->assertSame('S', $this->advice($this->customer(['gender' => 'male', 'height_cm' => 175, 'weight_kg' => 60]))['size']);
    }

    public function test_a_product_that_customers_return_as_too_small_gets_a_bigger_suggestion(): void
    {
        $customer = $this->customer(['gender' => 'male', 'height_cm' => 178, 'weight_kg' => 75]);
        $this->assertSame('L', $this->advice($customer)['size']);

        foreach (range(1, 2) as $i) {
            $this->bought($this->customer(), $this->shirt, 'L', ReturnRequest::REASON_TOO_SMALL);
        }

        $advice = $this->advice($customer);
        $this->assertSame('XL', $advice['size']);
        $this->assertStringContainsString('صغيرة', implode(' ', $advice['notes']));
    }

    public function test_a_customer_who_returned_a_size_as_too_small_is_not_offered_it_again(): void
    {
        $customer = $this->customer(['gender' => 'male', 'height_cm' => 178, 'weight_kg' => 75]);
        $other = $this->product('Red Shirt', ['M', 'L', 'XL']);
        $this->bought($customer, $other, 'L', ReturnRequest::REASON_TOO_SMALL);

        $this->assertSame('XL', $this->advice($customer)['size']);
    }

    public function test_sizes_the_customer_kept_beat_the_body_chart(): void
    {
        $customer = $this->customer(['gender' => 'male', 'height_cm' => 178, 'weight_kg' => 75]);
        $other = $this->product('Green Shirt', ['S', 'M', 'L']);
        $this->bought($customer, $other, 'M');
        $this->bought($customer, $other, 'M');

        $advice = $this->advice($customer);
        $this->assertSame('M', $advice['size']);
    }

    public function test_the_nearest_available_size_is_offered_when_the_ideal_one_is_missing(): void
    {
        $small = $this->product('Small Shirt', ['XS', 'S', 'M']);

        $advice = $this->advice($this->customer(['gender' => 'male', 'height_cm' => 178, 'weight_kg' => 90]), $small);
        $this->assertSame('M', $advice['size']);
        $this->assertStringContainsString('XL', implode(' ', $advice['notes']));
    }

    public function test_web_product_page_shows_the_suggestion_and_saves_measurements(): void
    {
        $customer = $this->customer(['gender' => 'male']);
        $page = route('products.show', $this->shirt);

        $this->actingAs($customer)->get($page)->assertOk()->assertSee(route('profile.measurements.update'));

        $this->from($page)
            ->put(route('profile.measurements.update'), ['height_cm' => 178, 'weight_kg' => 75])
            ->assertRedirect($page);
        $this->assertSame([178, 75], [$customer->fresh()->height_cm, $customer->fresh()->weight_kg]);

        $this->get($page)->assertOk()->assertSee('data-ts-suggested-size>L<', false);
        $this->get(route('profile.edit'))->assertOk()->assertSee('value="178"', false);
    }

    public function test_the_size_box_and_measurements_card_are_translated(): void
    {
        $customer = $this->customer(['gender' => 'male', 'height_cm' => 178, 'weight_kg' => 75]);
        $this->bought($this->customer(), $this->shirt, 'L', ReturnRequest::REASON_TOO_SMALL);
        $this->bought($this->customer(), $this->shirt, 'L', ReturnRequest::REASON_TOO_SMALL);

        $this->actingAs($customer);
        $problems = [];
        foreach (['en', 'tr'] as $locale) {
            $html = $this->withSession(['locale' => $locale])->get(route('products.show', $this->shirt))->getContent();
            if (! preg_match('#<div class="border rounded p-2 mb-3 small" id="size-advice".*?</form>#su', $html, $box)) {
                $problems[] = "[$locale] size box missing";

                continue;
            }
            if (preg_match('/\p{Arabic}/u', strip_tags($box[0] ?? 'missing'))) {
                $problems[] = "[$locale] size box: ".trim(preg_replace('/\s+/u', ' ', strip_tags($box[0])));
            }
        }

        $this->assertSame([], $problems, implode("\n", $problems));
    }
}
