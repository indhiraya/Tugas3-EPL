<?php

namespace Tests\Feature;

use App\Enums\PaymentMethod;
use App\Enums\PaymentStatus;
use App\Models\Customer;
use App\Models\Order;
use App\Models\Payment;
use App\Services\Payments\PaymentSettlementService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Characterization tests pinning the exact numeric output of the invoice
 * (nota) before invoice.blade.php stops depending on @inject (Batch 2-I).
 * Must stay green, unchanged, after the refactor.
 *
 * renderInvoice() already passes 'paidAmount'/'changeAmount' the way the
 * refactored view will consume them; the current @inject-based view simply
 * ignores those extra variables and recomputes the same values internally
 * via the same PaymentSettlementService, so these assertions hold both
 * before and after the refactor.
 */
class InvoiceCharacterizationTest extends TestCase
{
    use RefreshDatabase;

    private function createOrderWithTotalPrice(float $totalPrice): Order
    {
        $order = Order::factory()->make();
        $order->total_price = $totalPrice;
        $order->saveQuietly(); // Skip events/observers

        return $order;
    }

    private function renderInvoice(Order $order): string
    {
        $paymentSettlementService = app(PaymentSettlementService::class);

        return view('invoice', [
            'order' => $order,
            'paidAmount' => $paymentSettlementService->getPaidAmount($order) / 100,
            'changeAmount' => $paymentSettlementService->getChangeAmount($order) / 100,
        ])->render();
    }

    public function test_invoice_shows_exact_paid_amount_and_per_method_breakdown_for_multi_payment_order(): void
    {
        $order = $this->createOrderWithTotalPrice(100.00);
        $order->customer()->associate(Customer::factory()->create());
        $order->saveQuietly(); // Keep total_price; a normal save() would let
        // OrderObserver recalculate it from items (none exist here) to 0.

        Payment::factory()->create([
            'order_id' => $order->id,
            'amount' => 50.00,
            'method' => PaymentMethod::Cash->value,
            'status' => PaymentStatus::Successful->value,
            'reference' => null,
        ]);

        Payment::factory()->create([
            'order_id' => $order->id,
            'amount' => 30.00,
            'method' => PaymentMethod::Card->value,
            'status' => PaymentStatus::Successful->value,
            'reference' => 'CARD-123',
        ]);

        Payment::factory()->create([
            'order_id' => $order->id,
            'amount' => 20.00,
            'method' => PaymentMethod::Ewallet->value,
            'status' => PaymentStatus::Successful->value,
            'reference' => 'GOPAY-456',
        ]);

        $order = $order->fresh();

        // Ground truth from the service, independent of the view.
        $this->assertSame(10000, app(PaymentSettlementService::class)->getPaidAmount($order));
        $this->assertSame(0, app(PaymentSettlementService::class)->getRemainingAmount($order));
        $this->assertSame(0, app(PaymentSettlementService::class)->getChangeAmount($order));

        $html = $this->renderInvoice($order);

        $this->assertStringContainsString('CASH', $html);
        $this->assertStringContainsString(number_format(50), $html);
        $this->assertStringContainsString('CARD', $html);
        $this->assertStringContainsString('CARD-123', $html);
        $this->assertStringContainsString(number_format(30), $html);
        $this->assertStringContainsString('E-WALLET', $html);
        $this->assertStringContainsString('GOPAY-456', $html);
        $this->assertStringContainsString(number_format(20), $html);
        $this->assertStringContainsString('TOTAL PAID', $html);
        $this->assertStringContainsString(number_format(100), $html); // total paid, fully settled
        $this->assertStringNotContainsString('CHANGE', $html); // no overpayment, no change row
    }

    public function test_invoice_shows_exact_change_for_cash_overpayment(): void
    {
        $order = $this->createOrderWithTotalPrice(75.00);
        $order->customer()->associate(Customer::factory()->create());
        $order->saveQuietly(); // Keep total_price; see note above.

        Payment::factory()->create([
            'order_id' => $order->id,
            'amount' => 100.00,
            'method' => PaymentMethod::Cash->value,
            'status' => PaymentStatus::Successful->value,
        ]);

        $order = $order->fresh();

        // Ground truth from the service, independent of the view.
        $this->assertSame(10000, app(PaymentSettlementService::class)->getPaidAmount($order));
        $this->assertSame(0, app(PaymentSettlementService::class)->getRemainingAmount($order));
        $this->assertSame(2500, app(PaymentSettlementService::class)->getChangeAmount($order));

        $html = $this->renderInvoice($order);

        $this->assertStringContainsString('CASH', $html);
        $this->assertStringContainsString('TOTAL PAID', $html);
        $this->assertStringContainsString(number_format(100), $html);
        $this->assertStringContainsString('CHANGE', $html);
        $this->assertStringContainsString(number_format(25), $html);
    }

    /**
     * Guards the Batch 2-I goal itself: the view must only display data its
     * caller prepared, not resolve services on its own via @inject/app().
     */
    public function test_invoice_view_does_not_use_inject(): void
    {
        $source = file_get_contents(resource_path('views/invoice.blade.php'));

        $this->assertStringNotContainsString('@inject', $source);
    }
}
