<?php

namespace Tests\Unit;

use App\Enums\OrderStatus;
use App\Models\Order;
use App\Services\Reporting\OrderStatsCalculator;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Karakterisasi OrderStatsCalculator::calculateStats() sebelum literal status
 * 'new'/'processing' pada SQL mentah diganti dengan OrderStatus::value (Aktivitas 7.b).
 */
class OrderStatsCalculatorTest extends TestCase
{
    use RefreshDatabase;

    public function test_open_orders_counts_only_new_and_processing_statuses(): void
    {
        Order::factory()->count(2)->create(['status' => OrderStatus::New]);
        Order::factory()->create(['status' => OrderStatus::Processing]);
        Order::factory()->create(['status' => OrderStatus::Completed]);
        Order::factory()->create(['status' => OrderStatus::Cancelled]);

        $stats = app(OrderStatsCalculator::class)->calculateStats(Order::query(), Order::query());

        $this->assertSame(5, $stats['totalOrders']);
        $this->assertSame(3, $stats['openOrders']);
    }
}
