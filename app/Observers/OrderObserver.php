<?php

namespace App\Observers;

use App\Enums\OrderStatus;
use App\Events\OrderStatusChanged;
use App\Models\Order;
use App\Services\Orders\OrderCalculationService;

class OrderObserver
{
    public function __construct(private OrderCalculationService $orderCalculationService) {}

    public function saving(Order $order): void
    {
        $order->total_price = $this->orderCalculationService->calculateTotalPrice($order);
    }

    public function saved(Order $order): void
    {
        if ($order->isDirty('status')) {
            $oldStatus = $order->getOriginal('status');
            // If oldStatus is already an OrderStatus enum, use it directly
            // If it's a string, convert it to enum
            $oldStatusEnum = $oldStatus instanceof OrderStatus ? $oldStatus :
                            ($oldStatus ? OrderStatus::from($oldStatus) : null);
            $newStatus = $order->status;

            OrderStatusChanged::dispatch($order, $oldStatusEnum, $newStatus);
        }
    }

    public function deleting(Order $order): void
    {
        $this->orderCalculationService->handleOrderDeletion($order);
    }
}
