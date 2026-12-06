<?php

namespace App\Filament\Resources\Orders\Components;

use App\Enums\OrderStatus;
use App\Models\Order;
use Filament\Actions\Action;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\ToggleButtons;
use Filament\Schemas\Components\Component;

class OrderDetailsForm
{
    protected const ORDER_NUMBER_PREFIX = 'OR-';

    protected const ORDER_NUMBER_MIN = 100000;

    protected const ORDER_NUMBER_MAX = 999999;

    /** @return array<Component> */
    public static function getSchema(): array
    {
        return [
            static::getNumberField(),
            static::getCustomerField(),
            static::getStatusField(),
            static::getNotesField(),
        ];
    }

    protected static function getNumberField(): TextInput
    {
        return TextInput::make('number')
            ->default(static::generateOrderNumber())
            ->disabled()
            ->dehydrated()
            ->required()
            ->maxLength(32)
            ->unique(Order::class, 'number', ignoreRecord: true);
    }

    protected static function generateOrderNumber(): string
    {
        return static::ORDER_NUMBER_PREFIX . random_int(static::ORDER_NUMBER_MIN, static::ORDER_NUMBER_MAX);
    }

    protected static function getCustomerField(): Select
    {
        return Select::make('customer_id')
            ->label(__('resources/order.customer'))
            ->relationship('customer', 'name')
            ->preload()
            ->required()
            ->createOptionForm([
                TextInput::make('name')
                    ->label(__('resources/order.customer.name'))
                    ->required()
                    ->maxLength(255),
            ])
            ->createOptionAction(
                callback: fn (Action $action) => $action
                    ->modalHeading(__('resources/order.actions.create_customer'))
                    ->modalSubmitActionLabel(__('resources/order.actions.create_customer'))
                    ->modalWidth('lg')
            )
            ->autofocus(fn (string $operation): bool => $operation === 'create');
    }

    protected static function getStatusField(): ToggleButtons
    {
        return ToggleButtons::make('status')
            ->inline()
            ->options(OrderStatus::class)
            ->default(OrderStatus::New)
            ->required();
    }

    protected static function getNotesField(): Textarea
    {
        return Textarea::make('notes')
            ->rows(3)
            ->columnSpanFull();
    }
}
