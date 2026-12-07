<?php

namespace Tests\Unit;

use App\Filament\Resources\Orders\OrderResource;
use App\Filament\Resources\Products\ProductResource;
use App\Models\Category;
use App\Models\Customer;
use App\Models\Order;
use App\Models\Product;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * PHPStan property.nonObject: customer_id (orders) dan category_id
 * (products) nullable di database -- getGlobalSearchResultDetails() bisa
 * benar-benar menerima record dengan relasi null di alur nyata. Diperbaiki
 * dengan ?-> + array_filter() (baris detail dihilangkan, bukan diisi null)
 * alih-alih mengabaikan lewat anotasi.
 */
class GlobalSearchResultDetailsTest extends TestCase
{
    use RefreshDatabase;

    public function test_order_search_result_details_includes_customer_name_when_present(): void
    {
        $customer = Customer::factory()->create(['name' => 'Budi']);
        $order = Order::factory()->create(['customer_id' => $customer->id]);

        $details = OrderResource::getGlobalSearchResultDetails($order);

        $this->assertSame(['Customer' => 'Budi'], $details);
    }

    public function test_order_search_result_details_omits_customer_when_null(): void
    {
        $order = Order::factory()->create(['customer_id' => null]);

        $details = OrderResource::getGlobalSearchResultDetails($order);

        $this->assertArrayNotHasKey('Customer', $details);
    }

    public function test_product_search_result_details_includes_category_name_when_present(): void
    {
        $category = Category::factory()->create(['name' => 'Minuman']);
        $product = Product::factory()->create(['category_id' => $category->id]);

        $details = ProductResource::getGlobalSearchResultDetails($product);

        $this->assertSame(['Category' => 'Minuman'], $details);
    }

    public function test_product_search_result_details_omits_category_when_null(): void
    {
        $product = Product::factory()->create(['category_id' => null]);

        $details = ProductResource::getGlobalSearchResultDetails($product);

        $this->assertArrayNotHasKey('Category', $details);
    }
}
