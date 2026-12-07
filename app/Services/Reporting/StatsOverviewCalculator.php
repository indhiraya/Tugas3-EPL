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
    public function calculateTrendComparison(string $table, ?string $column, DateRange $range): array
    {
        $previousRange = $range->previous();

        $current = $this->getValueForPeriod($table, $column, $range);
        $previous = $this->getValueForPeriod($table, $column, $previousRange);

        $diff = $current - $previous;
        $trend = $this->calculateTrend($diff);

        return compact('current', 'diff', 'trend');
    }

    /**
     * Get the sum or count for a table within a single period
     */
    protected function getValueForPeriod(string $table, ?string $column, DateRange $period): mixed
    {
        $query = $this->buildPeriodQuery($table, $period);

        return $column !== null ? $query->sum($column) : (int) $query->count();
    }

    /**
     * Build the base query for a table scoped to a date period
     *
     * Split by table (rather than a single ternary-assigned $query) so
     * each branch keeps a concrete Builder<Order>/Builder<Customer> type
     * -- PHPStan could not previously narrow the union type enough to
     * know notCancelled() (an Order-only scope) was only ever called on
     * a Builder<Order>, even though that was always true at runtime.
     *
     * @return Builder<Order> | Builder<Customer>
     */
    protected function buildPeriodQuery(string $table, DateRange $period): Builder
    {
        // SQL: SELECT ... FROM customers WHERE created_at BETWEEN :start AND :end
        if ($table === self::TABLE_CUSTOMERS) {
            return Customer::query()
                ->whereBetween('created_at', [$period->start, $period->end]);
        }

        // SQL: SELECT ... FROM orders WHERE created_at BETWEEN :start AND :end AND status != 'cancelled'
        $query = Order::query()
            ->withoutGlobalScopes()
            ->whereBetween('created_at', [$period->start, $period->end]);

        if ($table === self::TABLE_ORDERS) {
            $query->notCancelled();
        }

        return $query;
    }

    /**
     * @return array<string, string>
     */
    protected function calculateTrend(int | float $diff): array
    {
        $isPositive = $diff >= 0;
        $direction = $isPositive ? 'increase' : 'decrease';

        return $this->getTrendConfig($isPositive, $direction);
    }

    /**
     * @return array<string, string>
     */
    protected function getTrendConfig(bool $isPositive, string $direction): array
    {
        return [
            'direction' => __('widgets/stats-overview.trend.' . $direction),
            'icon' => $isPositive ? 'heroicon-m-arrow-trending-up' : 'heroicon-m-arrow-trending-down',
            'color' => $isPositive ? 'success' : 'danger',
        ];
    }
}
