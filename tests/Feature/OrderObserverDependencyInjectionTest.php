<?php

namespace Tests\Feature;

use App\Enums\OrderStatus;
use App\Models\Order;
use App\Services\Inventory\InventoryService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Mockery\MockInterface;
use Tests\TestCase;

/**
 * Membuktikan manfaat DI dari Batch 2-C: InventoryService kini bisa di-mock
 * lewat container, dan OrderObserver (di-resolve ulang oleh Laravel setiap
 * event Eloquent terpicu -- lihat Illuminate\Events\Dispatcher::createClassCallable(),
 * yang memanggil $this->container->make($class) tanpa cache) ikut menerima
 * instance yang di-bind ini lewat constructor injection.
 */
class OrderObserverDependencyInjectionTest extends TestCase
{
    use RefreshDatabase;

    public function test_order_observer_resolves_inventory_service_from_the_container(): void
    {
        $this->mock(InventoryService::class, function (MockInterface $mock) {
            $mock->shouldReceive('adjustForOrderSaved')->once();
        });

        // saveQuietly() melewati event Eloquent (termasuk OrderObserver) untuk
        // pembuatan awal, agar hanya SATU save() -- yang mengubah status di
        // bawah -- yang memicu saved() dan memanggil InventoryService.
        $order = Order::factory()->make(['status' => OrderStatus::New]);
        $order->saveQuietly();

        $order->status = OrderStatus::Processing;
        $order->save();
    }
}
