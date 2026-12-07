<?php

namespace Tests\Feature;

use App\Enums\OrderStatus;
use App\Filament\Resources\Orders\Pages\CreateOrder;
use App\Models\Category;
use App\Models\Customer;
use App\Models\Order;
use App\Models\Product;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

/**
 * Karakterisasi (bukan perbaikan) celah overselling lewat dua baris repeater
 * produk sama. Stok produk 10; dua baris untuk PRODUK YANG SAMA, qty 6 dan
 * 6 -- masing-masing <= 10 (lolos per baris), tapi jumlahnya 12 > 10.
 *
 * Hasil yang teramati (dipin apa adanya): form TIDAK menolak (tersimpan 2
 * baris order_item qty 6+6), dan saat status dipindah ke Processing,
 * stok_quantity produk menjadi NEGATIF (10 -> -2) -- overselling nyata
 * terjadi. TIDAK diperbaiki di sini; lihat docs/REENGINEERING.md untuk
 * analisis app/Services/Orders/OrderFormValidator.php:80-91
 * (hasSufficientStock membandingkan tiap baris terhadap stok yang SAMA,
 * tidak menjumlahkan qty per product_id dulu).
 */
class OrderItemsDuplicateProductOversellingTest extends TestCase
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

    public function test_two_repeater_rows_for_the_same_product_oversell_stock_when_each_row_is_individually_within_limit(): void
    {
        $category = Category::factory()->create(['is_visible' => true]);
        $product = Product::factory()->create([
            'category_id' => $category->id,
            'is_visible' => true,
            'stock_quantity' => 10,
        ]);
        $customer = Customer::factory()->create();

        $page = Livewire::test(CreateOrder::class)
            ->fillForm(['customer_id' => $customer->id, 'notes' => 'overselling-characterization']);

        $page->goToNextWizardStep();

        $items = $page->get('data.items');
        $targetKey = null;
        foreach ($items as $key => $item) {
            if ($item['product_id'] === $product->id) {
                $targetKey = $key;

                break;
            }
        }

        $this->assertNotNull($targetKey, 'Produk harus muncul sebagai satu baris repeater sejak awal.');

        // Dua baris produk sama, qty 6 dan 6 -- masing-masing <= stok 10,
        // tapi jumlahnya 12 > 10.
        $items[$targetKey]['qty'] = 6;
        $duplicateKey = $targetKey . '-duplicate';
        $items[$duplicateKey] = $items[$targetKey];
        $items[$duplicateKey]['qty'] = 6;

        $page->set('data.items', $items);

        $page->call('create')->assertHasNoFormErrors();

        $order = Order::query()->where('notes', 'overselling-characterization')->firstOrFail();

        $rows = $order->items()->where('product_id', $product->id)->get();
        $this->assertCount(2, $rows);
        $this->assertSame(12, (int) $rows->sum('qty'));

        // Stok belum tersentuh pada status New.
        $this->assertSame(10, $product->fresh()->stock_quantity);

        $order->status = OrderStatus::Processing;
        $order->save();

        // Overselling: stok menjadi negatif (10 - 12 = -2).
        $this->assertSame(-2, $product->fresh()->stock_quantity);
    }
}
