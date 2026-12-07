<?php

namespace App\Filament\Widgets;

use App\Services\Reporting\ChartDataService;
use Filament\Widgets\ChartWidget;
use Illuminate\Contracts\Support\Htmlable;

class OrdersChart extends ChartWidget
{
    protected static ?int $sort = 1;

    public function getHeading(): string | Htmlable | null
    {
        return __('widgets/orders-chart.heading');
    }

    protected function getData(): array
    {
        $chartDataService = app(ChartDataService::class);
        $data = $chartDataService->getOrdersChartData();

        return $chartDataService->buildChartResponse(
            $data,
            __('widgets/orders-chart.datasets.label'),
            __('widgets/orders-chart.labels')
        );
    }

    protected function getType(): string
    {
        return 'line';
    }
}
