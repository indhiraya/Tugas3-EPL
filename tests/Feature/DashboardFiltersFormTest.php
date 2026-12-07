<?php

namespace Tests\Feature;

use App\Filament\Pages\Dashboard;
use App\Filament\Widgets\StatsOverviewWidget;
use App\Models\Order;
use App\Models\Product;
use App\Models\User;
use Filament\Widgets\StatsOverviewWidget\Stat;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Livewire\Livewire;
use Malzariey\FilamentDaterangepickerFilter\Fields\DateRangePicker;
use Tests\TestCase;

class DashboardFiltersFormTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config(['app.locale' => 'en']);

        $user = User::factory()->create();

        $this->actingAs($user);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    public function test_date_range_field_shows_helper_text_icon_and_quick_ranges(): void
    {
        $now = Carbon::create(2024, 6, 10, 12);
        Carbon::setTestNow($now);

        $component = Livewire::test(Dashboard::class);

        $field = $component->instance()->getFiltersForm()->getComponentByStatePath('created_at');

        $this->assertInstanceOf(DateRangePicker::class, $field);
        $this->assertSame('heroicon-o-calendar-days', $field->getPrefixIcon());
        $this->assertNotNull($field->getHelperTextId());

        $this->assertSame([
            'Hari ini' => [$now->toDateString(), $now->toDateString()],
            '7 hari terakhir' => [$now->copy()->subDays(6)->toDateString(), $now->toDateString()],
            '30 hari terakhir' => [$now->copy()->subDays(29)->toDateString(), $now->toDateString()],
            'Bulan ini' => [$now->copy()->startOfMonth()->toDateString(), $now->copy()->endOfMonth()->toDateString()],
            'Bulan lalu' => [$now->copy()->subMonthNoOverflow()->startOfMonth()->toDateString(), $now->copy()->subMonthNoOverflow()->endOfMonth()->toDateString()],
            'Tahun ini' => [$now->copy()->startOfYear()->toDateString(), $now->copy()->endOfYear()->toDateString()],
        ], $field->getRanges());

        $component->assertSee('Klik untuk mengubah rentang tanggal');
    }

    /**
     * @return array<int, Stat>
     */
    private function getWidgetStatsFor(string $dateFilter): array
    {
        $component = Livewire::test(StatsOverviewWidget::class, [
            'pageFilters' => ['created_at' => $dateFilter],
        ]);

        return (fn () => $this->getStats())->call($component->instance());
    }

    public function test_changing_the_date_range_filter_passes_the_correct_range_to_the_stats_widget(): void
    {
        $day = Carbon::create(2024, 6, 10, 12);
        Carbon::setTestNow($day);

        $product = Product::factory()->create();
        $order = Order::factory()->create([
            'status' => 'new',
            'created_at' => $day,
            'updated_at' => $day,
        ]);
        $order->items()->create(['product_id' => $product->id, 'qty' => 1, 'unit_price' => 10000]);

        $outsideRangeDay = $day->copy()->subMonth();
        $outsideOrder = Order::factory()->create([
            'status' => 'new',
            'created_at' => $outsideRangeDay,
            'updated_at' => $outsideRangeDay,
        ]);
        $outsideOrder->items()->create(['product_id' => $product->id, 'qty' => 1, 'unit_price' => 999999]);

        $dateFilter = $day->format('d/m/Y') . ' - ' . $day->format('d/m/Y');

        $dashboard = Livewire::test(Dashboard::class)
            ->set('filters.created_at', $dateFilter);

        $pageFilters = $dashboard->get('filters');

        $this->assertSame(['created_at' => $dateFilter], $pageFilters);

        // Filament's Page passes `pageFilters => $this->filters` straight into
        // each dashboard widget (vendor/filament/filament/src/Pages/Page.php),
        // so feeding the dashboard's own filter state into the widget must
        // resolve to the order inside the selected range, not the one outside it.
        [$revenueInRange] = $this->getWidgetStatsFor($pageFilters['created_at']);
        [$revenueOutsideRange] = $this->getWidgetStatsFor(
            $outsideRangeDay->format('d/m/Y') . ' - ' . $outsideRangeDay->format('d/m/Y')
        );

        $this->assertNotSame($revenueOutsideRange->getValue(), $revenueInRange->getValue());
    }
}
