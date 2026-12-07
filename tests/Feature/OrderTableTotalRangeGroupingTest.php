<?php

namespace Tests\Feature;

use App\Enums\OrderTotalRange;
use App\Filament\Resources\Orders\Pages\ListOrders;
use App\Models\Order;
use App\Models\Product;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

class OrderTableTotalRangeGroupingTest extends TestCase
{
    use RefreshDatabase;

    private Product $product;

    protected function setUp(): void
    {
        parent::setUp();

        Filament::setCurrentPanel('admin');

        $permission = Permission::findOrCreate('view_any_order', 'web');

        $user = User::factory()->create();
        $user->givePermissionTo($permission);

        $this->actingAs($user);

        $this->product = Product::factory()->create();
    }

    private function orderWithTotal(float $unitPrice, ?Carbon $createdAt = null): Order
    {
        $order = Order::factory()->create([
            'status' => 'new',
            'created_at' => $createdAt ?? now(),
            'updated_at' => $createdAt ?? now(),
        ]);
        $order->items()->create([
            'product_id' => $this->product->id,
            'qty' => 1,
            'unit_price' => $unitPrice,
        ]);

        return $order->fresh();
    }

    public function test_total_price_group_counts_orders_by_range_boundaries(): void
    {
        $orders = [
            OrderTotalRange::Under100k->value => [$this->orderWithTotal(99_999.99)],
            OrderTotalRange::Between100kAnd500k->value => [
                $this->orderWithTotal(100_000),
                $this->orderWithTotal(499_999.99),
            ],
            OrderTotalRange::Between500kAnd1m->value => [
                $this->orderWithTotal(500_000),
                $this->orderWithTotal(999_999.99),
            ],
            OrderTotalRange::Over1m->value => [$this->orderWithTotal(1_000_000)],
        ];

        $component = Livewire::test(ListOrders::class)
            ->set('tableGrouping', 'total_price');

        $group = $component->instance()->getTable()->getGroup('total_price');
        $this->assertNotNull($group);

        foreach ($orders as $rangeValue => $recordsInRange) {
            $count = (clone Order::query())
                ->tap(fn ($query) => $group->scopeQueryByKey($query, $rangeValue))
                ->count();

            $this->assertSame(
                count($recordsInRange),
                $count,
                "Range [{$rangeValue}] should contain " . count($recordsInRange) . ' order(s).'
            );
        }
    }

    public function test_created_at_group_still_works_alongside_the_total_price_group(): void
    {
        $dayOne = now();
        $dayTwo = now()->addDay();

        $this->orderWithTotal(10_000, $dayOne);
        $this->orderWithTotal(20_000, $dayOne);
        $this->orderWithTotal(30_000, $dayTwo);

        $component = Livewire::test(ListOrders::class)
            ->set('tableGrouping', 'created_at');

        $table = $component->instance()->getTable();

        $this->assertNotNull($table->getGroup('created_at'));
        $this->assertNotNull($table->getGroup('total_price'));

        $group = $table->getGroup('created_at');

        $countForDayOne = (clone Order::query())
            ->tap(fn ($query) => $group->scopeQueryByKey($query, $dayOne->toDateString()))
            ->count();
        $countForDayTwo = (clone Order::query())
            ->tap(fn ($query) => $group->scopeQueryByKey($query, $dayTwo->toDateString()))
            ->count();

        $this->assertSame(2, $countForDayOne);
        $this->assertSame(1, $countForDayTwo);
    }

    public function test_total_price_column_sorts_ascending_and_descending_without_grouping(): void
    {
        $low = $this->orderWithTotal(50_000);
        $mid = $this->orderWithTotal(250_000);
        $high = $this->orderWithTotal(750_000);

        Livewire::test(ListOrders::class)
            ->sortTable('total_price', 'asc')
            ->assertCanSeeTableRecords([$low, $mid, $high], inOrder: true);

        Livewire::test(ListOrders::class)
            ->sortTable('total_price', 'desc')
            ->assertCanSeeTableRecords([$high, $mid, $low], inOrder: true);
    }

    /**
     * While grouped, Filament orders the query by the GROUP column first and
     * the regular sort column second (HasRecords::applyTableQuery). Grouping
     * by 'total_price' and sorting by 'total_price' therefore collapse into
     * a single `ORDER BY total_price <group direction>` clause, and
     * sortTable()'s direction has no effect. The group's own direction is
     * controlled instead via the `tableGrouping` suffix ('total_price:desc'),
     * per CanGroupRecords::getTableGroupingDirection() — that is the
     * "padanan di Filament terpasang" this test exercises.
     */
    public function test_total_price_column_sorts_correctly_while_grouped_by_total_price(): void
    {
        $low = $this->orderWithTotal(50_000);
        $mid = $this->orderWithTotal(250_000);
        $high = $this->orderWithTotal(750_000);

        Livewire::test(ListOrders::class)
            ->set('tableGrouping', 'total_price')
            ->assertCanSeeTableRecords([$low, $mid, $high], inOrder: true);

        Livewire::test(ListOrders::class)
            ->set('tableGrouping', 'total_price:desc')
            ->assertCanSeeTableRecords([$high, $mid, $low], inOrder: true);
    }
}
