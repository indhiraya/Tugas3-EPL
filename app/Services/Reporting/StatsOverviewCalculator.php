<?php

namespace App\Services\Reporting;

use App\Helpers\DateRange;
use App\Models\Customer;
use App\Models\Order;
use Illuminate\Database\Eloquent\Builder;

class StatsOverviewCalculator
{
    public const TABLE_ORDERS = 'orders';

    public const TABLE_CUSTOMERS = 'customers';

    /**
     * Calculate statistics with trend comparison
     *
     * @return array{current: mixed, diff: int|float, trend: array<string,string>}
     */
    public static function calculateTrendComparison(string $table, ?string $column, DateRange $range): array
    {
        $previousRange = $range->previous();

        $current = self::getValueForPeriod($table, $column, $range);
        $previous = self::getValueForPeriod($table, $column, $previousRange);

        $diff = $current - $previous;
        $trend = self::calculateTrend($diff);

        return compact('current', 'diff', 'trend');
    }

    /**
     * Get the sum or count for a table within a single period
     */
    protected static function getValueForPeriod(string $table, ?string $column, DateRange $period): mixed
    {
        $query = self::buildPeriodQuery($table, $period);

        return $column !== null ? $query->sum($column) : (int) $query->count();
    }

    /**
     * Build the base query for a table scoped to a date period
     *
     * @return Builder<Order> | Builder<Customer>
     */
    protected static function buildPeriodQuery(string $table, DateRange $period): Builder
    {
        // SQL: SELECT ... FROM orders WHERE created_at BETWEEN :start AND :end AND status != 'cancelled'
        // SQL: SELECT ... FROM customers WHERE created_at BETWEEN :start AND :end
        $query = $table === self::TABLE_CUSTOMERS
            ? Customer::query()
            : Order::query()->withoutGlobalScopes();

        $query->whereBetween('created_at', [$period->start, $period->end]);

        if ($table === self::TABLE_ORDERS) {
            $query->notCancelled();
        }

        return $query;
    }

    /**
     * @return array<string, string>
     */
    protected static function calculateTrend(int | float $diff): array
    {
        $isPositive = $diff >= 0;
        $direction = $isPositive ? 'increase' : 'decrease';

        return self::getTrendConfig($isPositive, $direction);
    }

    /**
     * @return array<string, string>
     */
    protected static function getTrendConfig(bool $isPositive, string $direction): array
    {
        return [
            'direction' => __('widgets/stats-overview.trend.' . $direction),
            'icon' => $isPositive ? 'heroicon-m-arrow-trending-up' : 'heroicon-m-arrow-trending-down',
            'color' => $isPositive ? 'success' : 'danger',
        ];
    }
}
