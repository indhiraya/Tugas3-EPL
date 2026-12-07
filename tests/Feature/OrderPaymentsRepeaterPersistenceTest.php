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
 * PaymentSettlementService::addPayment() secara langsung, tapi SEJAK batch
 * 2-E ia memakai ulang aturan sanitizeReference() milik service yang sama
 * (lewat mutateRelationshipDataBeforeCreateUsing/BeforeSaveUsing) —
 * PERUBAHAN PERILAKU DISENGAJA, lihat docs/REENGINEERING.md. Yang masih
 * TIDAK diterapkan: pengecekan isPaid()/getRemainingAmount()/batas nilai
 * maksimum sebelum menyimpan (di luar cakupan 2-E). Validasi jumlah > 0
 * sudah ada sejak sebelumnya lewat ->minValue(1)/->required() pada field
 * amount (OrderPaymentsRepeater::getAmountField()), bukan baru di 2-E.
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

    public function test_saving_payments_repeater_masks_reference_using_payment_settlement_service_sanitizer(): void
    {
        $order = $this->processingOrderWithItem();

        // 16 digit ini sengaja meniru bentuk nomor kartu (PAN). Sejak
        // batch 2-E, OrderPaymentsRepeater menerapkan
        // PaymentSettlementService::sanitizeReference() (regex \d{13,19})
        // lewat mutateRelationshipDataBeforeCreateUsing(), sehingga nilai
        // ini HARUS tersimpan termasking, bukan mentah lagi.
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
            'reference' => '****',
        ]);

        $this->assertDatabaseMissing('payments', [
            'order_id' => $order->id,
            'reference' => $rawReference,
        ]);
    }

    /**
     * Mencerminkan aturan PaymentSettlementService::addPayment() yang
     * menolak amount <= 0 -- di form ini diwujudkan lewat
     * ->minValue(1)/->required() pada getAmountField() (ada sejak
     * sebelum batch 2-E, bukan ditambahkan di sini).
     */
    public function test_saving_payments_repeater_rejects_zero_amount_with_a_clear_error(): void
    {
        $order = $this->processingOrderWithItem();

        Livewire::test(EditOrder::class, ['record' => $order->getKey()])
            ->fillForm([
                'payments' => [
                    [
                        'method' => PaymentMethod::Cash->value,
                        'amount' => 0,
                        'status' => PaymentStatus::Successful->value,
                        'reference' => null,
                    ],
                ],
            ])
            ->call('save')
            ->assertHasFormErrors(['payments.0.amount' => 'min']);

        $this->assertDatabaseMissing('payments', ['order_id' => $order->id]);
    }

    public function test_saving_payments_repeater_rejects_negative_amount_with_a_clear_error(): void
    {
        $order = $this->processingOrderWithItem();

        Livewire::test(EditOrder::class, ['record' => $order->getKey()])
            ->fillForm([
                'payments' => [
                    [
                        'method' => PaymentMethod::Cash->value,
                        'amount' => -50,
                        'status' => PaymentStatus::Successful->value,
                        'reference' => null,
                    ],
                ],
            ])
            ->call('save')
            ->assertHasFormErrors(['payments.0.amount' => 'min']);

        $this->assertDatabaseMissing('payments', ['order_id' => $order->id]);
    }
}
