<?php

namespace Tests\Feature;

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
 * Karakterisasi (bukan perbaikan) perilaku SAAT INI bila repeater item
 * pesanan diisi dua baris untuk PRODUK YANG SAMA. Jalur UI normal
 * (OrderItemsRepeater::formatItemsState()/buildProductQuery()) membangun
 * repeater satu baris per produk dari katalog -- duplikat secara struktural
 * tidak bisa terjadi lewat interaksi form biasa. Tes ini mensimulasikan
 * data array dua baris produk sama secara langsung (mis. klien yang
 * memanipulasi payload).
 *
 * Hasil yang teramati (dipin apa adanya): TIDAK ADA validasi yang menolak,
 * TIDAK ADA penggabungan -- order tersimpan dengan DUA baris order_item
 * terpisah untuk product_id yang sama, masing-masing qty sesuai yang
 * dikirim (2 dan 3), bukan digabung jadi satu baris qty 5.
 */
class OrderItemsDuplicateProductTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Filament::setCurrentPanel('admin');

        $permissions = ['view_any_order', 'view_order', 'create_order'];
        foreach ($permissions as $permission) {
            Permission::findOrCreate($permission, 'web');
        }

        $user = User::factory()->create();
        $user->givePermissionTo($permissions);

        $this->actingAs($user);
    }

    public function test_submitting_two_repeater_rows_for_the_same_product_via_create_order(): void
    {
        $category = Category::factory()->create(['is_visible' => true]);
        $product = Product::factory()->create([
            'category_id' => $category->id,
            'is_visible' => true,
            'stock_quantity' => 50,
        ]);
        $customer = Customer::factory()->create();

        $page = Livewire::test(CreateOrder::class)
            ->fillForm(['customer_id' => $customer->id, 'notes' => 'duplicate-product-characterization']);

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

        // Duplikasi baris produk yang sama di bawah key repeater yang
        // berbeda, keduanya qty > 0 -- mensimulasikan payload yang
        // memuat produk yang sama dua kali.
        $items[$targetKey]['qty'] = 2;
        $duplicateKey = $targetKey . '-duplicate';
        $items[$duplicateKey] = $items[$targetKey];
        $items[$duplicateKey]['qty'] = 3;

        $page->set('data.items', $items);

        $page->call('create')->assertHasNoFormErrors();

        $order = Order::query()->where('notes', 'duplicate-product-characterization')->firstOrFail();

        $rows = $order->items()->where('product_id', $product->id)->orderBy('qty')->get();

        $this->assertCount(2, $rows);
        $this->assertSame(2, $rows[0]->qty);
        $this->assertSame(3, $rows[1]->qty);
    }
}
