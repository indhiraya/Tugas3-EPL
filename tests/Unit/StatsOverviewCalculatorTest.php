<?php

namespace Tests\Unit;

use App\Helpers\DateRange;
use App\Models\Customer;
use App\Models\Order;
use App\Models\Product;
use App\Services\Reporting\StatsOverviewCalculator;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

class StatsOverviewCalculatorTest extends TestCase
{
    use RefreshDatabase;

    private function dayRange(Carbon $day): DateRange
    {
        return new DateRange($day->copy()->startOfDay(), $day->copy()->endOfDay(), 'perDay');
    }

    private function orderWithTotal(string $status, int $unitPrice, Carbon $createdAt): Order
    {
        $product = Product::factory()->create();
        $order = Order::factory()->create([
            'status' => $status,
            'created_at' => $createdAt,
            'updated_at' => $createdAt,
        ]);
        $order->items()->create(['product_id' => $product->id, 'qty' => 1, 'unit_price' => $unitPrice]);

        return $order->fresh();
    }

    public function test_order_count_excludes_cancelled_but_includes_soft_deleted(): void
    {
        $day = Carbon::create(2024, 6, 10, 12);
        $range = $this->dayRange($day);

        $this->orderWithTotal('new', 10000, $day);
        $softDeleted = $this->orderWithTotal('processing', 20000, $day);
        $softDeleted->delete();
        $this->orderWithTotal('cancelled', 999999, $day);
        $this->orderWithTotal('new', 5000, $day->copy()->subDay());

        $result = app(StatsOverviewCalculator::class)->calculateTrendComparison('orders', null, $range);

        $this->assertSame(2, $result['current']);
    }

    public function test_order_revenue_sum_excludes_cancelled_but_includes_soft_deleted(): void
    {
        $day = Carbon::create(2024, 6, 10, 12);
        $range = $this->dayRange($day);

        $this->orderWithTotal('new', 10000, $day);
        $softDeleted = $this->orderWithTotal('processing', 20000, $day);
        $softDeleted->delete();
        $this->orderWithTotal('cancelled', 999999, $day);

        $result = app(StatsOverviewCalculator::class)->calculateTrendComparison('orders', 'total_price', $range);

        $this->assertSame(3000000.0, (float) $result['current']);
    }

    public function test_customer_count_respects_soft_delete_scope_unlike_orders(): void
    {
        $day = Carbon::create(2024, 6, 10, 12);
        $range = $this->dayRange($day);

        Customer::factory()->create(['created_at' => $day]);
        $softDeleted = Customer::factory()->create(['created_at' => $day]);
        $softDeleted->delete();
        Customer::factory()->create(['created_at' => $day->copy()->subDay()]);

        $result = app(StatsOverviewCalculator::class)->calculateTrendComparison('customers', null, $range);

        $this->assertSame(1, $result['current']);
    }

    public function test_unknown_table_falls_back_to_counting_orders_without_cancellation_filter(): void
    {
        $day = Carbon::create(2024, 6, 10, 12);
        $range = $this->dayRange($day);

        $this->orderWithTotal('cancelled', 10000, $day);

        $result = app(StatsOverviewCalculator::class)->calculateTrendComparison('unknown', null, $range);

        $this->assertSame(1, $result['current']);
    }

    public function test_trend_comparison_reports_increase_when_current_exceeds_previous(): void
    {
        $day = Carbon::create(2024, 6, 10, 12);
        $range = $this->dayRange($day);

        $this->orderWithTotal('new', 10000, $day);
        $this->orderWithTotal('new', 10000, $day);
        // DateRange::previous() untuk rentang satu hari mundur 2 hari (bukan 1),
        // karena diffInDays membulatkan 23:59:59.999999 menjadi 1 hari. Perilaku
        // ini di-pin sebagaimana adanya, lihat docs/LOG-REFACTORING.md.
        $this->orderWithTotal('new', 10000, $day->copy()->subDays(2));

        $result = app(StatsOverviewCalculator::class)->calculateTrendComparison('orders', null, $range);

        $this->assertSame(2, $result['current']);
        $this->assertSame(1, $result['diff']);
        $this->assertSame(__('widgets/stats-overview.trend.increase'), $result['trend']['direction']);
        $this->assertSame('heroicon-m-arrow-trending-up', $result['trend']['icon']);
        $this->assertSame('success', $result['trend']['color']);
    }

    public function test_trend_comparison_reports_decrease_when_current_below_previous(): void
    {
        $day = Carbon::create(2024, 6, 10, 12);
        $range = $this->dayRange($day);

        $this->orderWithTotal('new', 10000, $day);
        $this->orderWithTotal('new', 10000, $day->copy()->subDays(2));
        $this->orderWithTotal('new', 10000, $day->copy()->subDays(2));

        $result = app(StatsOverviewCalculator::class)->calculateTrendComparison('orders', null, $range);

        $this->assertSame(1, $result['current']);
        $this->assertSame(-1, $result['diff']);
        $this->assertSame(__('widgets/stats-overview.trend.decrease'), $result['trend']['direction']);
        $this->assertSame('heroicon-m-arrow-trending-down', $result['trend']['icon']);
        $this->assertSame('danger', $result['trend']['color']);
    }
}
