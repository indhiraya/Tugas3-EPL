<?php

namespace App\Listeners;

use App\Events\OrderStatusChanged;
use App\Services\Inventory\InventoryService;

/**
 * SENGAJA sinkron (TIDAK mengimplementasikan ShouldQueue): penyesuaian stok
 * harus terjadi di dalam transaksi request yang sama dengan penyimpanan
 * Order, bukan ditunda ke antrean.
 */
class AdjustStockOnOrderStatusChange
{
    public function __construct(private InventoryService $inventoryService) {}

    public function handle(OrderStatusChanged $event): void
    {
        $this->inventoryService->handleStatusChange($event->order, $event->oldStatus, $event->newStatus);
    }
}
