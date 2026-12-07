<?php

namespace App\Services\Reporting;

use App\Enums\OrderStatus;
use App\Models\Order;
use Flowframe\Trend\Trend;
use Flowframe\Trend\TrendValue;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

class OrderStatsCalculator
{
    /**
     * Calculate order statistics
     *
     * @param  Builder<Order>  $baseQuery
     * @param  Builder<Order>  $baseTrendQuery
     * @return array<string, mixed>
     */
    public function calculateStats(Builder $baseQuery, Builder $baseTrendQuery): array
    {
        // Clone to avoid mutating the shared page table query builder.
        // Aggregate functions (COUNT/SUM/AVG) without GROUP BY always
        // return exactly one row, even when zero rows match the WHERE
        // clause (COUNT becomes 0, SUM/AVG become null) -- so first()
        // can never actually return null here.
        /** @var object{total_orders: int|string, open_orders: int|string|null, avg_price: float|string|null} $stats */
        $stats = $baseQuery->clone()->selectRaw(implode(', ', [
            'COUNT(*) as total_orders',
            'SUM(CASE WHEN status IN (?, ?) THEN 1 ELSE 0 END) as open_orders',
            'AVG(total_price) as avg_price',
        ]), [OrderStatus::New->value, OrderStatus::Processing->value])->first();

        $orderData = $this->calculateTrendData($baseTrendQuery);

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
     * @param  Builder<Order>  $baseTrendQuery
     * @return Collection<int, TrendValue>
     */
    protected function calculateTrendData(Builder $baseTrendQuery): Collection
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
