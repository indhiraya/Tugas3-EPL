<?php

namespace App\Filament\Widgets;

use App\Services\Reporting\ChartDataService;
use Filament\Widgets\ChartWidget;
use Illuminate\Contracts\Support\Htmlable;

class CustomersChart extends ChartWidget
{
    protected static ?int $sort = 2;

    public function getHeading(): string | Htmlable | null
    {
        return __('widgets/customers-chart.heading');
    }

    protected function getData(): array
    {
        $chartDataService = app(ChartDataService::class);
        $data = $chartDataService->getCustomersChartData();

        return $chartDataService->buildChartResponse(
            $data,
            __('widgets/customers-chart.datasets.label'),
            __('widgets/customers-chart.labels')
        );
    }

    protected function getType(): string
    {
        return 'line';
    }
}
