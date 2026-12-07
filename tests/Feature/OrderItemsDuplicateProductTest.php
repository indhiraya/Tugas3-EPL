<?php

namespace Tests\Feature;

use App\Filament\Resources\Orders\Pages\CreateOrder;
use App\Models\Category;
use App\Models\Customer;
use App\Models\Product;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

/**
 * SEJAK batch 2-G, aturan bisnis berubah DENGAN SENGAJA: satu produk hanya
 * boleh muncul sekali per pesanan (lihat app/Filament/Resources/Orders/
 * Components/OrderItemsRepeater.php::getProductIdField(), ->distinct()).
 * Jalur UI normal tidak bisa membuat dua baris produk sama (repeater
 * dibangun satu baris per produk dari katalog), jadi tes ini tetap
 * mensimulasikan data array dua baris produk sama secara langsung.
 *
 * Perilaku SEBELUM batch 2-G (commit 0ebd3dc): order tersimpan dengan dua
 * baris order_item (qty 2 dan 3). Perilaku SEKARANG: validasi menolak
 * (pesan "Each product can only appear once in an order."), order tidak
 * tersimpan.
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

    public function test_submitting_two_repeater_rows_for_the_same_product_via_create_order_is_rejected(): void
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

        $page->call('create')->assertHasFormErrors(['items.' . $targetKey . '.product_id']);

        $this->assertDatabaseMissing('orders', ['notes' => 'duplicate-product-characterization']);
    }
}
