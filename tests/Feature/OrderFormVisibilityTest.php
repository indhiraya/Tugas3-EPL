<?php

namespace Tests\Feature;

use App\Enums\OrderStatus;
use App\Filament\Resources\Orders\Pages\CreateOrder;
use App\Filament\Resources\Orders\Pages\EditOrder;
use App\Models\Category;
use App\Models\Order;
use App\Models\Product;
use App\Models\User;
use Carbon\Carbon;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

class OrderFormVisibilityTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Filament::setCurrentPanel('admin');

        $permissions = ['view_any_order', 'view_order', 'create_order', 'update_order'];

        foreach ($permissions as $permission) {
            Permission::findOrCreate($permission, 'web');
        }

        $user = User::factory()->create();
        $user->givePermissionTo($permissions);

        $this->actingAs($user);
    }

    public function test_create_page_does_not_show_timestamps_or_total_sections(): void
    {
        $page = Livewire::test(CreateOrder::class);

        $page->assertDontSee(__('resources/order.total'));
        $page->assertDontSee('Created at');
        $page->assertDontSee('Updated at');
    }

    public function test_edit_page_shows_timestamps_and_total_with_exact_text(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-03-15 12:00:00', 'UTC'));

        $category = Category::factory()->create(['is_visible' => true]);
        $product = Product::factory()->create([
            'category_id' => $category->id,
            'is_visible' => true,
        ]);

        $order = Order::factory()->create([
            'status' => OrderStatus::Processing,
            'created_at' => Carbon::parse('2026-03-15 08:00:00', 'UTC'),
            'updated_at' => Carbon::parse('2026-03-15 11:30:00', 'UTC'),
        ]);
        $order->items()->create(['product_id' => $product->id, 'qty' => 2, 'unit_price' => 50000]);
        $order->refresh();

        $expectedCreatedAt = $order->created_at->copy()->setTimezone('Asia/Jakarta')->diffForHumans();
        $expectedUpdatedAt = $order->updated_at->copy()->setTimezone('Asia/Jakarta')->diffForHumans();
        $expectedTotal = 'Rp ' . number_format($order->total_price, 2, ',', '.');

        $page = Livewire::test(EditOrder::class, ['record' => $order->getKey()]);

        $page->assertSee(__('resources/order.total'));
        $page->assertSee('Created at');
        $page->assertSee('Updated at');
        $page->assertSee($expectedCreatedAt);
        $page->assertSee($expectedUpdatedAt);
        $page->assertSee($expectedTotal);
    }
}
