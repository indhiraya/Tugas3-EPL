<?php

namespace App\Enums;

enum OrderTotalRange: string
{
    case Under100k = 'under_100k';
    case Between100kAnd500k = 'between_100k_and_500k';
    case Between500kAnd1m = 'between_500k_and_1m';
    case Over1m = 'over_1m';

    public function label(): string
    {
        return match ($this) {
            self::Under100k => __('resources/order.total_range.under_100k'),
            self::Between100kAnd500k => __('resources/order.total_range.between_100k_and_500k'),
            self::Between500kAnd1m => __('resources/order.total_range.between_500k_and_1m'),
            self::Over1m => __('resources/order.total_range.over_1m'),
        };
    }

    /**
     * Inclusive lower bound in rupiah, matching the `total_price` value as
     * exposed by the Order model (MoneyCast divides the raw cents column by
     * 100 on read, so this is the same unit `$order->total_price` returns).
     */
    public function lowerBound(): ?float
    {
        return match ($this) {
            self::Under100k => null,
            self::Between100kAnd500k => 100_000.0,
            self::Between500kAnd1m => 500_000.0,
            self::Over1m => 1_000_000.0,
        };
    }

    /**
     * Exclusive upper bound in rupiah (same unit as {@see lowerBound()}).
     */
    public function upperBound(): ?float
    {
        return match ($this) {
            self::Under100k => 100_000.0,
            self::Between100kAnd500k => 500_000.0,
            self::Between500kAnd1m => 1_000_000.0,
            self::Over1m => null,
        };
    }

    public static function fromAmount(float $amount): self
    {
        return match (true) {
            $amount < 100_000 => self::Under100k,
            $amount < 500_000 => self::Between100kAnd500k,
            $amount < 1_000_000 => self::Between500kAnd1m,
            default => self::Over1m,
        };
    }

    /**
     * @return array<int, self>
     */
    public static function ordered(): array
    {
        return [
            self::Under100k,
            self::Between100kAnd500k,
            self::Between500kAnd1m,
            self::Over1m,
        ];
    }
}
