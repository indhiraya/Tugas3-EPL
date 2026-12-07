<?php

namespace Tests\Feature;

use App\Enums\OrderStatus;
use App\Models\Order;
use App\Services\Inventory\InventoryService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Mockery\MockInterface;
use Tests\TestCase;

/**
 * Sejak batch event stok, OrderObserver TIDAK LAGI bergantung langsung pada
 * InventoryService (lihat app/Observers/OrderObserver.php) -- ia hanya
 * memicu App\Events\OrderStatusChanged. InventoryService kini disuntikkan
 * ke App\Listeners\AdjustStockOnOrderStatusChange, yang di-resolve ulang
 * oleh container Laravel setiap listener non-ShouldQueue dijalankan
 * (mekanisme yang sama dengan resolusi Observer sebelumnya --
 * Illuminate\Events\Dispatcher memanggil $container->make($listenerClass)
 * tanpa cache). Tes ini diperbarui dari commit ec5fe0d (batch 2-C) untuk
 * membuktikan LISTENER, bukan lagi Observer, yang menerima instance dari
 * container.
 */
class OrderObserverDependencyInjectionTest extends TestCase
{
    use RefreshDatabase;

    public function test_adjust_stock_listener_resolves_inventory_service_from_the_container(): void
    {
        $this->mock(InventoryService::class, function (MockInterface $mock) {
            $mock->shouldReceive('handleStatusChange')->once();
        });

        // saveQuietly() melewati event Eloquent untuk pembuatan awal, agar
        // hanya SATU save() -- yang mengubah status di bawah -- yang
        // memicu OrderStatusChanged.
        $order = Order::factory()->make(['status' => OrderStatus::New]);
        $order->saveQuietly();

        $order->status = OrderStatus::Processing;
        $order->save();
    }
}
