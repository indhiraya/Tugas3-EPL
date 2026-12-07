<?php

namespace Tests\Feature;

use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Product;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Membuktikan constraint unique(order_id, product_id) pada tabel order_item
 * (migrasi 2026_02_25_000000_add_unique_constraint_to_order_item_table).
 * RefreshDatabase menjalankan migrasi ini terhadap database tes terisolasi
 * (:memory: SQLite, lihat phpunit.xml) -- BUKAN database lokal pemakai.
 */
class OrderItemUniqueConstraintTest extends TestCase
{
    use RefreshDatabase;

    public function test_inserting_a_duplicate_order_id_product_id_pair_throws_a_query_exception(): void
    {
        $order = Order::factory()->create();
        $product = Product::factory()->create();

        OrderItem::query()->create([
            'order_id' => $order->id,
            'product_id' => $product->id,
            'qty' => 1,
            'unit_price' => 1000,
        ]);

        $this->expectException(QueryException::class);

        OrderItem::query()->create([
            'order_id' => $order->id,
            'product_id' => $product->id,
            'qty' => 2,
            'unit_price' => 1000,
        ]);
    }

    public function test_inserting_distinct_order_id_product_id_pairs_succeeds(): void
    {
        $order = Order::factory()->create();
        $firstProduct = Product::factory()->create();
        $secondProduct = Product::factory()->create();

        OrderItem::query()->create([
            'order_id' => $order->id,
            'product_id' => $firstProduct->id,
            'qty' => 1,
            'unit_price' => 1000,
        ]);

        OrderItem::query()->create([
            'order_id' => $order->id,
            'product_id' => $secondProduct->id,
            'qty' => 2,
            'unit_price' => 2000,
        ]);

        $this->assertDatabaseCount('order_item', 2);
    }
}
