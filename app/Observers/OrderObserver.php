<?php

namespace App\Observers;

use App\Models\Order;
use App\Services\Inventory\InventoryService;
use App\Services\Orders\OrderCalculationService;

class OrderObserver
{
    public function __construct(private InventoryService $inventoryService) {}

    public function saving(Order $order): void
    {
        $order->total_price = OrderCalculationService::calculateTotalPrice($order);
    }

    public function saved(Order $order): void
    {
        $this->inventoryService->adjustForOrderSaved($order);
    }

    public function deleting(Order $order): void
    {
        OrderCalculationService::handleOrderDeletion($order);
    }
}
