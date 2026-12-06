<?php

namespace App\Filament\Resources\Orders\Pages;

use App\Enums\OrderStatus;
use App\Filament\Resources\Orders\OrderResource;
use App\Models\Order;
use Filament\Actions\CreateAction;
use Filament\Pages\Concerns\ExposesTableToWidgets;
use Filament\Resources\Pages\ListRecords;
use Filament\Schemas\Components\Tabs\Tab;

class ListOrders extends ListRecords
{
    use ExposesTableToWidgets;

    protected static string $resource = OrderResource::class;

    public function getTabs(): array
    {
        $statuses = [
            OrderStatus::New,
            OrderStatus::Processing,
            OrderStatus::Completed,
            OrderStatus::Cancelled,
        ];

        // Single query instead of 4 separate COUNT queries
        $counts = Order::query()
            ->selectRaw('status, count(*) as total')
            ->groupBy('status')
            ->pluck('total', 'status');

        $tabs = [
            'all' => Tab::make(__('resources/order.tabs.all')),
        ];

        foreach ($statuses as $status) {
            $tabs[$status->value] = Tab::make(__('resources/order.tabs.' . $status->value))
                // SQL: WHERE status = ':status'
                ->query(fn ($query) => $query->where('status', $status->value))
                ->badge($counts->get($status->value, 0))
                ->badgeColor($status->getColor());
        }

        return $tabs;
    }

    protected function getHeaderActions(): array
    {
        return [
            CreateAction::make(),
        ];
    }

    protected function getHeaderWidgets(): array
    {
        return OrderResource::getWidgets();
    }
}
