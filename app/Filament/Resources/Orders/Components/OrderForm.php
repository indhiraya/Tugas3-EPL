<?php

namespace App\Filament\Resources\Orders\Components;

use App\Enums\OrderStatus;
use App\Enums\PaymentMethod;
use App\Enums\PaymentStatus;
use App\Models\Order;
use Filament\Actions\Action;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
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

                            static::getPaymentFormSchema(),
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

    protected static function getPaymentFormSchema(): Repeater
    {
        return Repeater::make('payments')
            ->relationship()
            ->schema([
                static::getPaymentMethodField(),
                static::getPaymentAmountField(),
                static::getPaymentStatusField(),
                static::getPaymentReferenceField(),
            ])
            ->defaultItems(0)
            ->deletable()
            ->addActionLabel(__('resources/order.actions.add_payment'))
            ->hidden(fn (?Order $record): bool => $record?->status === OrderStatus::New)
            ->label(__('resources/order.payments'))
            ->columnSpanFull()
            ->columns(2);
    }

    protected static function getPaymentMethodField(): Select
    {
        return Select::make('method')
            ->label(__('resources/order.payment_method'))
            ->options(PaymentMethod::class)
            ->default(PaymentMethod::Cash)
            ->required()
            ->columnSpan(1);
    }

    protected static function getPaymentAmountField(): TextInput
    {
        return TextInput::make('amount')
            ->label(__('resources/order.amount'))
            ->numeric()
            ->prefix(static::CURRENCY_SYMBOL)
            ->rules(['regex:/^\d{1,6}(\.\d{0,2})?$/'])
            ->required()
            ->step(1000)
            ->minValue(1)
            ->columnSpan(1);
    }

    protected static function getPaymentStatusField(): Select
    {
        return Select::make('status')
            ->label(__('resources/order.payment_status'))
            ->options(PaymentStatus::class)
            ->default(PaymentStatus::Successful)
            ->required()
            ->columnSpan(1);
    }

    protected static function getPaymentReferenceField(): TextInput
    {
        return TextInput::make('reference')
            ->label(__('resources/order.payment_reference'))
            ->placeholder(__('resources/order.payment_reference_placeholder'))
            ->maxLength(191)
            ->columnSpan(1);
    }
}