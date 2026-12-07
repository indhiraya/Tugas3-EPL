<?php

namespace Tests\Feature;

use App\Enums\OrderStatus;
use App\Filament\Resources\Orders\Components\OrderTable;
use App\Models\Customer;
use App\Models\Order;
use App\Models\Payment;
use App\Models\Product;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Membuktikan aksi cetak PDF (OrderTable::getPdfAction()) meng-eager-load
 * relasi 'payments' (hasMany, yang dibaca ulang oleh invoice.blade.php lewat
 * $order->payments), bukan 'payment' (hasOne warisan) -- menutup N+1 yang
 * dicatat di docs/REENGINEERING.md A.3.
 *
 * Closure aksi diambil langsung lewat Action::getActionFunction() (method
 * publik Filament) dan dipanggil manual, TANPA mengirim StreamedResponse
 * yang dikembalikan -- sehingga baris $record->load(...) (sinkron) ikut
 * tereksekusi dan bisa diperiksa lewat relationLoaded(), tapi callback
 * streamDownload() (render Blade + dompdf, baru jalan saat response
 * benar-benar dikirim) TIDAK ikut terpanggil. Ini membuat tes stabil dan
 * cepat tanpa mengorbankan ketepatan pengecekan eager-load itu sendiri.
 */
class OrderTablePdfActionEagerLoadTest extends TestCase
{
    use RefreshDatabase;

    public function test_pdf_action_eager_loads_payments_relation_not_legacy_singular_payment(): void
    {
        $customer = Customer::factory()->create();
        $product = Product::factory()->create();
        $order = Order::factory()->create([
            'customer_id' => $customer->id,
            'status' => OrderStatus::Completed,
        ]);
        $order->items()->create(['product_id' => $product->id, 'qty' => 1, 'unit_price' => 1000]);
        Payment::factory()->create(['order_id' => $order->id]);

        $closure = OrderTable::getPdfAction()->getActionFunction();

        DB::flushQueryLog();
        DB::enableQueryLog();

        $response = $closure($order);

        DB::disableQueryLog();

        $this->assertTrue($order->relationLoaded('payments'));
        $this->assertFalse($order->relationLoaded('payment'));
        $this->assertSame('Symfony\Component\HttpFoundation\StreamedResponse', $response::class);
    }

    public function test_pdf_action_does_not_trigger_a_second_query_when_view_reads_payments_afterwards(): void
    {
        $customer = Customer::factory()->create();
        $product = Product::factory()->create();
        $order = Order::factory()->create([
            'customer_id' => $customer->id,
            'status' => OrderStatus::Completed,
        ]);
        $order->items()->create(['product_id' => $product->id, 'qty' => 1, 'unit_price' => 1000]);
        Payment::factory()->create(['order_id' => $order->id]);

        $closure = OrderTable::getPdfAction()->getActionFunction();
        $closure($order);

        DB::flushQueryLog();
        DB::enableQueryLog();

        // Simulasi akses $order->payments seperti di invoice.blade.php
        // (@foreach($order->payments->where('status', 'successful') ...)).
        $order->payments;

        $paymentsQueries = collect(DB::getQueryLog())
            ->filter(fn (array $query): bool => str_contains($query['query'], '"payments"'))
            ->count();

        DB::disableQueryLog();

        $this->assertSame(0, $paymentsQueries);
    }
}
