<?php

namespace App\Filament\Resources\Orders\Components;

use App\Enums\OrderStatus;
use App\Enums\PaymentMethod;
use App\Enums\PaymentStatus;
use App\Models\Order;
use App\Services\Payments\PaymentSettlementService;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;

class OrderPaymentsRepeater
{
    protected const CURRENCY_SYMBOL = 'Rp';

    public static function getRepeater(): Repeater
    {
        return Repeater::make('payments')
            ->relationship()
            ->schema([
                static::getMethodField(),
                static::getAmountField(),
                static::getStatusField(),
                static::getReferenceField(),
            ])
            ->defaultItems(0)
            ->deletable()
            ->addActionLabel(__('resources/order.actions.add_payment'))
            ->hidden(fn (?Order $record): bool => $record?->status === OrderStatus::New)
            ->label(__('resources/order.payments'))
            ->columnSpanFull()
            ->columns(2)
            ->mutateRelationshipDataBeforeCreateUsing(static::sanitizeReferenceInData(...))
            ->mutateRelationshipDataBeforeSaveUsing(static::sanitizeReferenceInData(...));
    }

    /**
     * Terapkan aturan sanitasi referensi yang sama dengan
     * PaymentSettlementService::sanitizeReference() (masking nomor
     * kartu/CVV) pada baris payments yang ditulis lewat Repeater ini.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    protected static function sanitizeReferenceInData(array $data): array
    {
        $data['reference'] = app(PaymentSettlementService::class)->sanitizeReference($data['reference'] ?? null);

        return $data;
    }

    protected static function getMethodField(): Select
    {
        return Select::make('method')
            ->label(__('resources/order.payment_method'))
            ->options(PaymentMethod::class)
            ->default(PaymentMethod::Cash)
            ->required()
            ->columnSpan(1);
    }

    protected static function getAmountField(): TextInput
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

    protected static function getStatusField(): Select
    {
        return Select::make('status')
            ->label(__('resources/order.payment_status'))
            ->options(PaymentStatus::class)
            ->default(PaymentStatus::Successful)
            ->required()
            ->columnSpan(1);
    }

    protected static function getReferenceField(): TextInput
    {
        return TextInput::make('reference')
            ->label(__('resources/order.payment_reference'))
            ->placeholder(__('resources/order.payment_reference_placeholder'))
            ->maxLength(191)
            ->columnSpan(1);
    }
}
