<?php

namespace Tests\Feature;

use App\Filament\Widgets\StatsOverviewWidget;
use App\Models\Customer;
use App\Models\Order;
use App\Models\Product;
use Filament\Widgets\StatsOverviewWidget\Stat;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Number;
use Livewire\Livewire;
use Tests\TestCase;

class StatsOverviewWidgetTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config(['app.locale' => 'en']);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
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

    /**
     * Freeze "now" at the given instant and build the 'd/m/Y - d/m/Y' filter
     * string the dashboard's date filter would send for that single day.
     *
     * Note: DateRangeService::getCarbonInstancesFromDateString parses a
     * date-only string by filling in the current time of day for both the
     * start and end instant, so a single-day filter actually only matches
     * records created at that exact instant. Freezing time keeps this
     * pre-existing quirk from making the test flaky; it is not something
     * this activity touches or fixes (see docs/LOG-REFACTORING.md).
     */
    private function freezeDayFilter(Carbon $instant): string
    {
        Carbon::setTestNow($instant);

        return $instant->format('d/m/Y') . ' - ' . $instant->format('d/m/Y');
    }

    /**
     * @return array<int, Stat>
     */
    private function getStatsFor(string $dateFilter): array
    {
        $component = Livewire::test(StatsOverviewWidget::class, [
            'pageFilters' => ['created_at' => $dateFilter],
        ]);

        return (fn () => $this->getStats())->call($component->instance());
    }

    public function test_stats_exclude_cancelled_orders_but_include_soft_deleted_orders(): void
    {
        $day = Carbon::create(2024, 6, 10, 12);
        $dateFilter = $this->freezeDayFilter($day);

        $this->orderWithTotal('new', 10000, $day);
        $softDeleted = $this->orderWithTotal('processing', 20000, $day);
        $softDeleted->delete();
        $this->orderWithTotal('cancelled', 999999, $day);
        Customer::factory()->create(['created_at' => $day]);

        [$revenue, $newCustomers, $newOrders] = $this->getStatsFor($dateFilter);

        $this->assertSame('Revenue', $revenue->getLabel());
        $this->assertSame('Rp ' . Number::format(30000 / 1000, 2, locale: 'en') . 'k', $revenue->getValue());

        $this->assertSame('New customers', $newCustomers->getLabel());
        $this->assertSame(Number::format(1, 0, locale: 'en'), $newCustomers->getValue());

        $this->assertSame('New orders', $newOrders->getLabel());
        $this->assertSame(Number::format(2, 0, locale: 'en'), $newOrders->getValue());
    }

    public function test_new_customer_count_excludes_soft_deleted_customer_unlike_orders(): void
    {
        $day = Carbon::create(2024, 6, 10, 12);
        $dateFilter = $this->freezeDayFilter($day);

        Customer::factory()->create(['created_at' => $day]);
        $softDeleted = Customer::factory()->create(['created_at' => $day]);
        $softDeleted->delete();

        [, $newCustomers] = $this->getStatsFor($dateFilter);

        $this->assertSame(Number::format(1, 0, locale: 'en'), $newCustomers->getValue());
    }

    public function test_revenue_and_order_charts_include_soft_deleted_order_values(): void
    {
        $day = Carbon::create(2024, 6, 10, 12);
        $dateFilter = $this->freezeDayFilter($day);

        $this->orderWithTotal('new', 10000, $day);
        $softDeleted = $this->orderWithTotal('processing', 20000, $day);
        $softDeleted->delete();
        $this->orderWithTotal('cancelled', 999999, $day);

        [$revenue, , $newOrders] = $this->getStatsFor($dateFilter);

        $this->assertEquals(3000000, array_sum($revenue->getChart()));
        $this->assertEquals(2, array_sum($newOrders->getChart()));
    }
}
