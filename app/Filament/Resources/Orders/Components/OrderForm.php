<?php

namespace App\Filament\Resources\Orders\Components;

use App\Models\Order;
use Filament\Actions\Action;
use Filament\Forms\Components\Repeater;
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
            Group::make()
                ->schema([
                    Section::make(__('resources/order.details'))
                        ->schema(static::getDetailsFormSchema()),

                    Section::make(__('resources/order.items'))
                        ->headerActions([
                            static::getResetItemsAction(),
                        ])
                        ->schema([
                            static::getItemsRepeater(),
                        ]),
                ])
                ->columnSpan(['lg' => fn (?Order $record): int => $record === null ? 3 : 2]),

            Section::make()
                ->schema([
                    Section::make()
                        ->schema([
                            TextEntry::make('created_at')
                                ->state(fn (Order $record): ?string => $record->created_at?->setTimezone(static::TIMEZONE)->diffForHumans()),

                            TextEntry::make('updated_at')
                                ->state(fn (Order $record): ?string => $record->updated_at?->setTimezone(static::TIMEZONE)->diffForHumans()),
                        ])
                        ->columnSpan(['lg' => 1])
                        ->hidden(fn (?Order $record): bool => $record === null),

                    Section::make()
                        ->schema([
                            TextEntry::make('total_price')
                                ->label(__('resources/order.total'))
                                ->state(fn (Order $record): ?string => $record->total_price !== null ? static::CURRENCY_SYMBOL . ' ' . number_format($record->total_price, 2, ',', '.') : null),

                            OrderPaymentsRepeater::getRepeater(),
                        ])
                        ->columnSpan(['lg' => 1])
                        ->hidden(fn (?Order $record): bool => $record === null),
                ])
                ->compact()
                ->columnSpan(['lg' => 1])
                ->hidden(fn (?Order $record): bool => $record === null),
        ];
    }

    /** @return array<Component> */
    public static function getDetailsFormSchema(): array
    {
        return OrderDetailsForm::getSchema();
    }

    public static function getResetItemsAction(): Action
    {
        return OrderItemsRepeater::getResetAction();
    }

    public static function getItemsRepeater(): Repeater
    {
        return OrderItemsRepeater::getRepeater();
    }
}