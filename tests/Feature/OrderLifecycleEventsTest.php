<?php

namespace Tests\Feature;

use App\Enums\OrderStatus;
use App\Filament\Resources\Orders\Pages\CreateOrder;
use App\Models\Category;
use App\Models\Customer;
use App\Models\Order;
use App\Models\Payment;
use App\Models\Product;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

/**
 * Karakterisasi urutan dan efek event siklus hidup Order (saving, saved, deleting)
 * sebelum logikanya dipindahkan dari Order::booted() ke OrderObserver (Aktivitas 6).
 */
class OrderLifecycleEventsTest extends TestCase
{
    use RefreshDatabase;

    private function visibleProduct(int $stock = 10, int $price = 1500): Product
    {
        $category = Category::factory()->create(['is_visible' => true]);

        return Product::factory()->create([
            'category_id' => $category->id,
            'is_visible' => true,
            'stock_quantity' => $stock,
            'price' => $price,
        ]);
    }

    public function test_saving_recalculates_total_price_from_items_overriding_any_manual_value(): void
    {
        $product = $this->visibleProduct();
        $order = Order::factory()->create(['status' => OrderStatus::New, 'total_price' => 0]);
        $order->items()->create(['product_id' => $product->id, 'qty' => 3, 'unit_price' => 1000]);

        $order->total_price = 999999;
        $order->save();

        $this->assertSame(3000.0, $order->total_price);
    }

    public function test_saved_deducts_stock_once_when_order_starts_consuming_and_restores_on_cancellation(): void
    {
        $product = $this->visibleProduct(stock: 10);
        $order = Order::factory()->create(['status' => OrderStatus::New]);
        $order->items()->create(['product_id' => $product->id, 'qty' => 4, 'unit_price' => 1000]);

        $order->status = OrderStatus::Processing;
        $order->save();
        $this->assertSame(6, $product->fresh()->stock_quantity);

        // Processing -> Completed: both consume stock, so no further deduction.
        $order->status = OrderStatus::Completed;
        $order->save();
        $this->assertSame(6, $product->fresh()->stock_quantity);

        $order->status = OrderStatus::Cancelled;
        $order->save();
        $this->assertSame(10, $product->fresh()->stock_quantity);
    }

    /**
     * Kasus "pesanan dibuat langsung dengan status yang mengonsumsi stok"
     * (ditulis sebelum batch event stok, sesuai instruksi). Order::saved()
     * untuk INSERT awal selalu isDirty('status')=true dengan
     * getOriginal('status')=null (model baru, belum ada original) --
     * tapi item tidak mungkin ada pada saat itu (butuh order_id yang baru
     * terbit). Item baru bisa ditambahkan SETELAH order tersimpan, dan
     * save() yang dipicu touch() dari OrderItem itu TIDAK lagi
     * isDirty('status') (status tak berubah lagi). Jadi stok TIDAK
     * berkurang sama sekali dalam skenario ini -- diverifikasi lewat
     * tinker, dipin di sini apa adanya, bukan perilaku yang diinginkan
     * atau diperbaiki.
     */
    public function test_creating_an_order_directly_with_a_stock_consuming_status_does_not_deduct_stock_for_items_added_after(): void
    {
        $product = $this->visibleProduct(stock: 10);

        $order = Order::factory()->create(['status' => OrderStatus::Processing]);
        $this->assertSame(10, $product->fresh()->stock_quantity);

        $order->items()->create(['product_id' => $product->id, 'qty' => 4, 'unit_price' => 1000]);

        $this->assertFalse($order->isDirty('status'));
        $this->assertSame(10, $product->fresh()->stock_quantity);
    }

    public function test_deleting_an_order_also_deletes_its_payments(): void
    {
        $order = Order::factory()->create(['status' => OrderStatus::Completed]);
        $payment = Payment::factory()->create(['order_id' => $order->id]);

        $order->delete();

        $this->assertSoftDeleted($order);
        $this->assertSoftDeleted($payment);
    }

    public function test_creating_an_order_through_the_filament_form_calculates_total_price_and_does_not_touch_stock(): void
    {
        Filament::setCurrentPanel('admin');

        $permissions = ['view_any_order', 'view_order', 'create_order'];
        foreach ($permissions as $permission) {
            Permission::findOrCreate($permission, 'web');
        }
        $user = User::factory()->create();
        $user->givePermissionTo($permissions);
        $this->actingAs($user);

        $product = $this->visibleProduct(stock: 10, price: 2500);
        $customer = Customer::factory()->create();

        $page = Livewire::test(CreateOrder::class)
            ->fillForm(['customer_id' => $customer->id, 'notes' => 'lifecycle-characterization']);

        $page->goToNextWizardStep();

        foreach ($page->get('data.items') as $key => $item) {
            if ($item['product_id'] === $product->id) {
                $page->set("data.items.{$key}.qty", 2);
            }
        }

        $page->call('create')->assertHasNoFormErrors();

        $order = Order::query()->where('notes', 'lifecycle-characterization')->firstOrFail();

        $this->assertSame(5000.0, $order->total_price);
        $this->assertSame(OrderStatus::New, $order->status);
        $this->assertSame(10, $product->fresh()->stock_quantity);
    }
}
