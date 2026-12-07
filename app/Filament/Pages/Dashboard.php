<?php

namespace App\Filament\Pages;

use Filament\Pages\Dashboard as BaseDashboard;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Malzariey\FilamentDaterangepickerFilter\Fields\DateRangePicker;

class Dashboard extends BaseDashboard
{
    use BaseDashboard\Concerns\HasFiltersForm;

    protected static string $routePath = '/dashboard';

    public function filtersForm(Schema $schema): Schema
    {
        return $schema
            ->components([
                Section::make()
                    ->schema([
                        DateRangePicker::make('created_at')
                            ->label(__('pages/dashboard.filter.date_range'))
                            ->helperText(__('pages/dashboard.filter.date_range_helper'))
                            ->prefixIcon('heroicon-o-calendar-days')
                            ->defaultThisMonth()
                            ->alwaysShowCalendar(false)
                            ->autoApply()
                            ->ranges([
                                __('pages/dashboard.filter.ranges.today') => [now(), now()],
                                __('pages/dashboard.filter.ranges.last_7_days') => [now()->subDays(6), now()],
                                __('pages/dashboard.filter.ranges.last_30_days') => [now()->subDays(29), now()],
                                __('pages/dashboard.filter.ranges.this_month') => [now()->startOfMonth(), now()->endOfMonth()],
                                __('pages/dashboard.filter.ranges.last_month') => [now()->subMonthNoOverflow()->startOfMonth(), now()->subMonthNoOverflow()->endOfMonth()],
                                __('pages/dashboard.filter.ranges.this_year') => [now()->startOfYear(), now()->endOfYear()],
                            ]),
                    ]),
            ]);
    }
}
