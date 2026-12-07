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
        foreach ($items as $item) {
            $stock = $stockLevels->get($item['product_id']);

            if ($stock !== null && $stock < (int) $item['qty']) {
                return false;
            }
        }

        return true;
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
