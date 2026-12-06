<?php

namespace Tests\Unit;

use App\Enums\OrderStatus;
use App\Filament\Widgets\LatestOrders;
use App\Models\Order;
use Filament\Facades\Filament;
use Filament\Tables\Table;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Karakterisasi query widget LatestOrders sebelum literal 'cancelled' pada
 * where('status', '!=', 'cancelled') diganti dengan scope Order::notCancelled() (Aktivitas 7.a).
 */
class LatestOrdersQueryTest extends TestCase
{
    use RefreshDatabase;

    public function test_table_query_excludes_cancelled_orders_only(): void
    {
        Filament::setCurrentPanel('admin');

        $new = Order::factory()->create(['status' => OrderStatus::New]);
        $processing = Order::factory()->create(['status' => OrderStatus::Processing]);
        $completed = Order::factory()->create(['status' => OrderStatus::Completed]);
        $cancelled = Order::factory()->create(['status' => OrderStatus::Cancelled]);

        $widget = new LatestOrders();
        $ids = $widget->table(Table::make($widget))->getQuery()->pluck('id');

        $this->assertTrue($ids->contains($new->id));
        $this->assertTrue($ids->contains($processing->id));
        $this->assertTrue($ids->contains($completed->id));
        $this->assertFalse($ids->contains($cancelled->id));
    }
}
