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
 * SEJAK batch 2-G, OrderFormValidator::hasSufficientStock() menjumlahkan
 * qty per product_id SEBELUM membandingkan ke stok (lihat
 * app/Services/Orders/OrderFormValidator.php), menutup celah overselling
 * yang sebelumnya dipin oleh tes ini (batch 2-F, commit 4bbf4a8): stok 10,
 * dua baris produk sama qty 6+6 (masing-masing <= 10, tapi total 12 > 10)
 * KINI DITOLAK validasi form, bukan tersimpan dengan stok yang berakhir
 * negatif. Tes ini diubah DENGAN SENGAJA untuk mencerminkan perilaku baru.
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

    public function test_two_repeater_rows_for_the_same_product_exceeding_stock_in_total_are_rejected(): void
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

        $page->call('create')->assertHasFormErrors(['items']);

        $this->assertDatabaseMissing('orders', ['notes' => 'overselling-characterization']);
        $this->assertSame(10, $product->fresh()->stock_quantity);
    }
}
