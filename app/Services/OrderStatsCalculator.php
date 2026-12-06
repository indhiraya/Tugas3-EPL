<?php

namespace App\Services;

use App\Enums\OrderStatus;
use Flowframe\Trend\Trend;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

class OrderStatsCalculator
{
    /**
     * Calculate order statistics
     *
     * @param  Builder<\App\Models\Order>  $baseQuery
     * @param  Builder<\App\Models\Order>  $baseTrendQuery
     * @return array<string, mixed>
     */
    public static function calculateStats(Builder $baseQuery, Builder $baseTrendQuery): array
    {
        // Clone to avoid mutating the shared page table query builder
        $stats = $baseQuery->clone()->selectRaw(implode(', ', [
            'COUNT(*) as total_orders',
            'SUM(CASE WHEN status IN (?, ?) THEN 1 ELSE 0 END) as open_orders',
            'AVG(total_price) as avg_price',
        ]), [OrderStatus::New->value, OrderStatus::Processing->value])->first();

        $orderData = self::calculateTrendData($baseTrendQuery);

        return [
            'totalOrders' => (int) $stats->total_orders,
            'orderData' => $orderData,
            'openOrders' => (int) $stats->open_orders,
            'averagePrice' => round((float) ($stats->avg_price ?? 0) / 100, precision: 2),
        ];
    }

    /**
     * Calculate trend data for orders
     *
     * @param  Builder<\App\Models\Order>  $baseTrendQuery
     * @return \Illuminate\Support\Collection<int, \Flowframe\Trend\TrendValue>
     */
    protected static function calculateTrendData(Builder $baseTrendQuery): Collection
    {
        $trendQuery = Trend::query($baseTrendQuery)
            ->between(
                start: now()->subYear(),
                end: now(),
            )
            ->perMonth();

        return $trendQuery->count();
    }
}