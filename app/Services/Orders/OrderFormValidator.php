<?php

namespace App\Services\Orders;

use App\Models\Product;
use Illuminate\Support\Collection;

class OrderFormValidator
{
    /**
     * Validate that the items array contains at least one item with quantity > 0
     */
    public static function validateItemsArray(mixed $value): bool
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
    public static function validateInventoryAvailability(mixed $value): bool
    {
        if (! is_array($value)) {
            return true; // Let other validation handle array validation
        }

        $itemsWithQty = static::filterItemsWithQuantity($value);

        if ($itemsWithQty->isEmpty()) {
            return true;
        }

        $stockLevels = static::fetchStockLevels($itemsWithQty);

        return static::hasSufficientStock($itemsWithQty, $stockLevels);
    }

    /**
     * Keep only items with a positive quantity and a product id
     *
     * @param  array<int|string, array<string, mixed>>  $items
     * @return Collection<int|string, array<string, mixed>>
     */
    protected static function filterItemsWithQuantity(array $items): Collection
    {
        return collect($items)
            ->filter(fn (array $item): bool => (int) ($item['qty'] ?? 0) > 0 && isset($item['product_id']));
    }

    /**
     * Single query to fetch all needed products at once instead of N+1
     *
     * @param  Collection<int|string, array<string, mixed>>  $items
     * @return Collection<int, int>
     */
    protected static function fetchStockLevels(Collection $items): Collection
    {
        return Product::query()
            ->whereIn('id', $items->pluck('product_id'))
            ->pluck('stock_quantity', 'id');
    }

    /**
     * @param  Collection<int|string, array<string, mixed>>  $items
     * @param  Collection<int, int>  $stockLevels
     */
    protected static function hasSufficientStock(Collection $items, Collection $stockLevels): bool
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
    public static function getItemsValidationMessage(): string
    {
        return __('resources/order.validation.at_least_one_item');
    }

    /**
     * Get validation error message for inventory
     */
    public static function getInventoryValidationMessage(): string
    {
        return __('resources/order.validation.insufficient_stock');
    }
}
