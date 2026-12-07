<?php

namespace Tests\Feature;

use App\Enums\OrderStatus;
use App\Enums\PaymentMethod;
use App\Enums\PaymentStatus;
use App\Filament\Resources\Orders\Pages\EditOrder;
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
 * Karakterisasi jalur tulis pembayaran lewat OrderPaymentsRepeater (Filament
 * Repeater::make('payments')->relationship(), app/Filament/Resources/Orders/
 * Components/OrderPaymentsRepeater.php:19-20). Jalur ini TIDAK memanggil
 * PaymentSettlementService::addPayment() sama sekali (diverifikasi Tahap 2-A,
 * lihat docs/REENGINEERING.md bagian A.3), sehingga:
 *  - sanitizeReference() (masking nomor kartu/CVV di PaymentSettlementService.php:124-135)
 *    TIDAK diterapkan — referensi tersimpan mentah;
 *  - tidak ada pengecekan isPaid()/getRemainingAmount() sebelum menyimpan.
 * Tes ini memin perilaku SAAT INI (apa adanya), bukan menilai baik/buruknya.
 */
class OrderPaymentsRepeaterPersistenceTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Filament::setCurrentPanel('admin');

        $permissions = ['view_any_order', 'view_order', 'update_order'];
        foreach ($permissions as $permission) {
            Permission::findOrCreate($permission, 'web');
        }

        $user = User::factory()->create();
        $user->givePermissionTo($permissions);

        $this->actingAs($user);
    }

    private function processingOrderWithItem(): Order
    {
        $category = Category::factory()->create(['is_visible' => true]);
        $product = Product::factory()->create([
            'category_id' => $category->id,
            'is_visible' => true,
            'stock_quantity' => 50,
        ]);

        $order = Order::factory()->create([
            'status' => OrderStatus::New,
            'customer_id' => Customer::factory()->create()->id,
        ]);
        $order->items()->create(['product_id' => $product->id, 'qty' => 1, 'unit_price' => 15000]);

        // Pindah ke Processing lewat save() biasa agar field "payments" terlihat
        // (OrderPaymentsRepeater::getRepeater() -> ->hidden(status === New)).
        $order->status = OrderStatus::Processing;
        $order->save();

        return $order->fresh();
    }

    public function test_saving_payments_repeater_writes_amount_and_status_directly_without_payment_settlement_service(): void
    {
        $order = $this->processingOrderWithItem();

        Livewire::test(EditOrder::class, ['record' => $order->getKey()])
            ->fillForm([
                'payments' => [
                    [
                        'method' => PaymentMethod::Cash->value,
                        'amount' => 150.00,
                        'status' => PaymentStatus::Successful->value,
                        'reference' => null,
                    ],
                ],
            ])
            ->call('save')
            ->assertHasNoFormErrors();

        $this->assertDatabaseHas('payments', [
            'order_id' => $order->id,
            'amount' => 15000, // MoneyCast: 150.00 * 100 (app/Casts/MoneyCast.php:28-32)
            'method' => PaymentMethod::Cash->value,
            'status' => PaymentStatus::Successful->value,
        ]);
    }

    public function test_saving_payments_repeater_stores_reference_raw_unlike_payment_settlement_service_sanitizer(): void
    {
        $order = $this->processingOrderWithItem();

        // 16 digit ini sengaja meniru bentuk nomor kartu (PAN). Lewat
        // PaymentSettlementService::sanitizeReference() (regex \d{13,19}),
        // nilai ini akan diganti menjadi '****'. Repeater TIDAK memanggil
        // sanitizer itu, jadi nilai mentah yang kita pin di sini.
        $rawReference = '4111111111111111';

        Livewire::test(EditOrder::class, ['record' => $order->getKey()])
            ->fillForm([
                'payments' => [
                    [
                        'method' => PaymentMethod::Card->value,
                        'amount' => 150.00,
                        'status' => PaymentStatus::Successful->value,
                        'reference' => $rawReference,
                    ],
                ],
            ])
            ->call('save')
            ->assertHasNoFormErrors();

        $this->assertDatabaseHas('payments', [
            'order_id' => $order->id,
            'reference' => $rawReference,
        ]);
    }
}
