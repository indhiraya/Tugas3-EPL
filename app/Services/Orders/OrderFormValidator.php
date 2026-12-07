<?php

namespace App\Services\Orders;

use App\Models\Product;
use Illuminate\Support\Collection;

class OrderFormValidator
{
    /**
     * Validate that the items array contains at least one item with quantity > 0
     */
    public function validateItemsArray(mixed $value): bool
    {
        if (! is_array($value)) {
            return false;
        }

        foreach ($value as $item) {
            if ((int) ($item['qty'] ?? 0) > 0) {
                return true;
            }
        }

        return false;
    }

    /**
     * Validate that all items have sufficient stock
     */
    public function validateInventoryAvailability(mixed $value): bool
    {
        if (! is_array($value)) {
            return true; // Let other validation handle array validation
        }

        $itemsWithQty = $this->filterItemsWithQuantity($value);

        if ($itemsWithQty->isEmpty()) {
            return true;
        }

        $stockLevels = $this->fetchStockLevels($itemsWithQty);

        return $this->hasSufficientStock($itemsWithQty, $stockLevels);
    }

    /**
     * Keep only items with a positive quantity and a product id
     *
     * @param  array<int|string, array<string, mixed>>  $items
     * @return Collection<int|string, array<string, mixed>>
     */
    protected function filterItemsWithQuantity(array $items): Collection
    {
        /** @var Collection<int|string, array<string, mixed>> $filtered */
        $filtered = collect($items)
            ->filter(fn (array $item): bool => (int) ($item['qty'] ?? 0) > 0 && isset($item['product_id']));

        return $filtered;
    }

    /**
     * Single query to fetch all needed products at once instead of N+1
     *
     * @param  Collection<int|string, array<string, mixed>>  $items
     * @return Collection<int, int>
     */
    protected function fetchStockLevels(Collection $items): Collection
    {
        return Product::query()
            ->whereIn('id', $items->pluck('product_id'))
            ->pluck('stock_quantity', 'id');
    }

    /**
     * @param  Collection<int|string, array<string, mixed>>  $items
     * @param  Collection<int, int>  $stockLevels
     */
    protected function hasSufficientStock(Collection $items, Collection $stockLevels): bool
    {
        $totalQtyByProduct = $this->sumQuantityByProduct($items);

        foreach ($totalQtyByProduct as $productId => $totalQty) {
            $stock = $stockLevels->get($productId);

            if ($stock !== null && $stock < $totalQty) {
                return false;
            }
        }

        return true;
    }

    /**
     * Sum requested quantities per product_id, so that multiple rows for
     * the same product (e.g. duplicate repeater rows) are checked against
     * stock in aggregate rather than independently.
     *
     * @param  Collection<int|string, array<string, mixed>>  $items
     * @return Collection<int, int>
     */
    protected function sumQuantityByProduct(Collection $items): Collection
    {
        return $items
            ->groupBy('product_id')
            ->map(fn (Collection $group): int => (int) $group->sum(fn (array $item): int => (int) $item['qty']));
    }

    /**
     * Get validation error message for items
     */
    public function getItemsValidationMessage(): string
    {
        return __('resources/order.validation.at_least_one_item');
    }

    /**
     * Get validation error message for inventory
     */
    public function getInventoryValidationMessage(): string
    {
        return __('resources/order.validation.insufficient_stock');
    }
}
