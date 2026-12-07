<?php

namespace Tests\Unit;

use App\Models\Product;
use App\Services\Orders\OrderFormValidator;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class OrderFormValidatorTest extends TestCase
{
    use RefreshDatabase;

    public function test_validates_inventory_availability_passes_when_stock_sufficient(): void
    {
        $product = Product::factory()->create(['stock_quantity' => 10]);

        $items = [
            [
                'product_id' => $product->id,
                'qty' => 5,
            ],
        ];

        $this->assertTrue(app(OrderFormValidator::class)->validateInventoryAvailability($items));
    }

    public function test_validates_inventory_availability_fails_when_insufficient_stock(): void
    {
        $product = Product::factory()->create(['stock_quantity' => 2]);

        $items = [
            [
                'product_id' => $product->id,
                'qty' => 5,
            ],
        ];

        $this->assertFalse(app(OrderFormValidator::class)->validateInventoryAvailability($items));
    }

    public function test_validates_inventory_availability_handles_mixed_products(): void
    {
        $product1 = Product::factory()->create(['stock_quantity' => 10]);
        $product2 = Product::factory()->create(['stock_quantity' => 2]);

        $items = [
            [
                'product_id' => $product1->id,
                'qty' => 5,
            ],
            [
                'product_id' => $product2->id,
                'qty' => 3, // This should fail
            ],
        ];

        $this->assertFalse(app(OrderFormValidator::class)->validateInventoryAvailability($items));
    }

    public function test_validates_inventory_availability_ignores_zero_quantity(): void
    {
        $product = Product::factory()->create(['stock_quantity' => 0]);

        $items = [
            [
                'product_id' => $product->id,
                'qty' => 0,
            ],
        ];

        $this->assertTrue(app(OrderFormValidator::class)->validateInventoryAvailability($items));
    }

    public function test_validates_inventory_availability_returns_true_when_value_is_not_array(): void
    {
        $this->assertTrue(app(OrderFormValidator::class)->validateInventoryAvailability('not-an-array'));
    }

    public function test_validates_inventory_availability_passes_when_stock_equals_quantity(): void
    {
        $product = Product::factory()->create(['stock_quantity' => 5]);

        $items = [
            [
                'product_id' => $product->id,
                'qty' => 5,
            ],
        ];

        $this->assertTrue(app(OrderFormValidator::class)->validateInventoryAvailability($items));
    }

    public function test_validates_inventory_availability_skips_item_when_product_not_found_in_database(): void
    {
        $items = [
            [
                'product_id' => 999999,
                'qty' => 5,
            ],
        ];

        $this->assertTrue(app(OrderFormValidator::class)->validateInventoryAvailability($items));
    }

    public function test_validates_inventory_availability_runs_single_query_when_items_present(): void
    {
        $product = Product::factory()->create(['stock_quantity' => 10]);

        $queryCount = 0;
        DB::listen(function () use (&$queryCount): void {
            $queryCount++;
        });

        app(OrderFormValidator::class)->validateInventoryAvailability([
            [
                'product_id' => $product->id,
                'qty' => 5,
            ],
        ]);

        $this->assertSame(1, $queryCount);
    }

    public function test_validates_inventory_availability_runs_no_query_when_no_valid_items(): void
    {
        $queryCount = 0;
        DB::listen(function () use (&$queryCount): void {
            $queryCount++;
        });

        app(OrderFormValidator::class)->validateInventoryAvailability([
            [
                'product_id' => 1,
                'qty' => 0,
            ],
        ]);

        $this->assertSame(0, $queryCount);
    }

    /**
     * Agregasi per produk (menutup celah overselling dari batch 2-F,
     * lihat tests/Feature/OrderItemsDuplicateProductOversellingTest.php):
     * dua baris produk sama yang jumlah totalnya melebihi stok ditolak,
     * meski masing-masing baris sendiri <= stok.
     */
    public function test_validates_inventory_availability_fails_when_duplicate_product_rows_exceed_stock_in_total(): void
    {
        $product = Product::factory()->create(['stock_quantity' => 10]);

        $items = [
            ['product_id' => $product->id, 'qty' => 6],
            ['product_id' => $product->id, 'qty' => 6],
        ];

        $this->assertFalse(app(OrderFormValidator::class)->validateInventoryAvailability($items));
    }

    public function test_validates_inventory_availability_passes_when_duplicate_product_rows_total_exactly_matches_stock(): void
    {
        $product = Product::factory()->create(['stock_quantity' => 10]);

        $items = [
            ['product_id' => $product->id, 'qty' => 6],
            ['product_id' => $product->id, 'qty' => 4],
        ];

        $this->assertTrue(app(OrderFormValidator::class)->validateInventoryAvailability($items));
    }

    public function test_validates_inventory_availability_aggregates_each_product_independently(): void
    {
        $sufficientProduct = Product::factory()->create(['stock_quantity' => 10]);
        $insufficientProduct = Product::factory()->create(['stock_quantity' => 5]);

        $items = [
            ['product_id' => $sufficientProduct->id, 'qty' => 6],
            ['product_id' => $sufficientProduct->id, 'qty' => 4], // total 10, pas dengan stok
            ['product_id' => $insufficientProduct->id, 'qty' => 6], // tunggal, melebihi stok 5
        ];

        // Produk kedua yang gagal tidak boleh "tertutupi" atau terpengaruh
        // oleh agregasi produk pertama yang justru pas/lolos.
        $this->assertFalse(app(OrderFormValidator::class)->validateInventoryAvailability($items));
    }
}
