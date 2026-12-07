<?php

namespace Tests\Unit;

use App\Enums\OrderStatus;
use App\Models\Order;
use App\Services\Reporting\ChartDataService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/**
 * Karakterisasi ChartDataService::getOrdersChartData() sebelum literal 'cancelled'
 * pada where('status', '!=', 'cancelled') diganti dengan scope Order::notCancelled()
 * (Aktivitas 10.a). withoutGlobalScopes() tetap dipertahankan sehingga order
 * soft-deleted harus tetap terhitung.
 */
class ChartDataServiceTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    public function test_orders_chart_data_excludes_only_cancelled_orders(): void
    {
        Carbon::setTestNow(Carbon::create(2026, 6, 15));

        Order::factory()->create(['status' => OrderStatus::New, 'created_at' => Carbon::create(2026, 3, 10)]);
        Order::factory()->create(['status' => OrderStatus::Processing, 'created_at' => Carbon::create(2026, 3, 10)]);
        Order::factory()->create(['status' => OrderStatus::Completed, 'created_at' => Carbon::create(2026, 3, 10)]);
        Order::factory()->create(['status' => OrderStatus::Cancelled, 'created_at' => Carbon::create(2026, 3, 10)]);

        $data = app(ChartDataService::class)->getOrdersChartData();

        // Index 2 = Maret (bulan ke-3, 0-based) pada array 12 bulan hasil perMonth().
        $this->assertSame(3, $data[2]);
    }

    public function test_orders_chart_data_still_counts_soft_deleted_orders(): void
    {
        Carbon::setTestNow(Carbon::create(2026, 6, 15));

        $order = Order::factory()->create(['status' => OrderStatus::New, 'created_at' => Carbon::create(2026, 1, 20)]);
        $order->delete();

        $data = app(ChartDataService::class)->getOrdersChartData();

        $this->assertSame(1, $data[0]);
    }

    public function test_orders_chart_data_only_counts_current_year(): void
    {
        Carbon::setTestNow(Carbon::create(2026, 6, 15));

        Order::factory()->create(['status' => OrderStatus::New, 'created_at' => Carbon::create(2026, 1, 5)]);
        Order::factory()->create(['status' => OrderStatus::New, 'created_at' => Carbon::create(2025, 12, 31)]);
        Order::factory()->create(['status' => OrderStatus::New, 'created_at' => Carbon::create(2027, 1, 1)]);

        $data = app(ChartDataService::class)->getOrdersChartData();

        $this->assertSame(1, $data[0]);
        $this->assertSame(12, count($data));
        $this->assertSame(1, array_sum($data));
    }
}
