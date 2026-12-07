<?php

namespace Tests\Feature;

use App\Enums\OrderStatus;
use App\Events\OrderStatusChanged;
use App\Models\Order;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Tests\TestCase;

/**
 * Membuktikan OrderObserver::saved() memicu OrderStatusChanged HANYA pada
 * kondisi yang persis sama dengan kondisi lama InventoryService::
 * adjustForOrderSaved() bertindak: $order->isDirty('status').
 */
class OrderStatusChangedEventTest extends TestCase
{
    use RefreshDatabase;

    public function test_event_is_dispatched_exactly_once_when_order_status_changes(): void
    {
        $order = Order::factory()->make(['status' => OrderStatus::New]);
        $order->saveQuietly();

        Event::fake([OrderStatusChanged::class]);

        $order->status = OrderStatus::Processing;
        $order->save();

        Event::assertDispatchedTimes(OrderStatusChanged::class, 1);
        Event::assertDispatched(function (OrderStatusChanged $event) use ($order): bool {
            return $event->order->is($order)
                && $event->oldStatus === OrderStatus::New
                && $event->newStatus === OrderStatus::Processing;
        });
    }

    public function test_event_is_not_dispatched_when_saving_without_a_status_change(): void
    {
        $order = Order::factory()->make(['status' => OrderStatus::New]);
        $order->saveQuietly();

        Event::fake([OrderStatusChanged::class]);

        $order->notes = 'tidak mengubah status';
        $order->save();

        Event::assertNotDispatched(OrderStatusChanged::class);
    }
}
