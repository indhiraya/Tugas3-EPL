<?php

namespace App\Filament\Resources\Orders\Components;

use App\Models\Order;
use Filament\Infolists\Components\TextEntry;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\Group;
use Filament\Schemas\Components\Section;

class OrderForm
{
    protected const TIMEZONE = 'Asia/Jakarta';

    protected const CURRENCY_SYMBOL = 'Rp';

    /**
     * @return array<Component>
     */
    public static function getSchema(): array
    {
        return [
            static::getDetailsAndItemsColumn(),
            static::getTimestampsAndTotalColumn(),
        ];
    }

    private static function getDetailsAndItemsColumn(): Component
    {
        return Group::make()
            ->schema([
                Section::make(__('resources/order.details'))
                    ->schema(OrderDetailsForm::getSchema()),

                Section::make(__('resources/order.items'))
                    ->headerActions([
                        OrderItemsRepeater::getResetAction(),
                    ])
                    ->schema([
                        OrderItemsRepeater::getRepeater(),
                    ]),
            ])
            ->columnSpan(['lg' => fn (?Order $record): int => $record === null ? 3 : 2]);
    }

    private static function getTimestampsAndTotalColumn(): Component
    {
        return Section::make()
            ->schema([
                static::getTimestampsSection(),
                static::getTotalAndPaymentsSection(),
            ])
            ->compact()
            ->columnSpan(['lg' => 1])
            ->hidden(fn (?Order $record): bool => $record === null);
    }

    private static function getTimestampsSection(): Component
    {
        return Section::make()
            ->schema([
                TextEntry::make('created_at')
                    ->state(fn (Order $record): ?string => $record->created_at?->setTimezone(static::TIMEZONE)->diffForHumans()),

                TextEntry::make('updated_at')
                    ->state(fn (Order $record): ?string => $record->updated_at?->setTimezone(static::TIMEZONE)->diffForHumans()),
            ])
            ->columnSpan(['lg' => 1])
            ->hidden(fn (?Order $record): bool => $record === null);
    }

    private static function getTotalAndPaymentsSection(): Component
    {
        return Section::make()
            ->schema([
                TextEntry::make('total_price')
                    ->label(__('resources/order.total'))
                    ->state(fn (Order $record): ?string => $record->total_price !== null ? static::CURRENCY_SYMBOL . ' ' . number_format($record->total_price, 2, ',', '.') : null),

                OrderPaymentsRepeater::getRepeater(),
            ])
            ->columnSpan(['lg' => 1])
            ->hidden(fn (?Order $record): bool => $record === null);
    }
}