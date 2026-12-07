<?php

namespace App\Filament\Resources\Orders\Components;

use App\Enums\OrderStatus;
use App\Filament\Resources\Products\ProductResource;
use App\Models\Order;
use App\Models\Product;
use App\Services\Orders\OrderFormValidator;
use Closure;
use Filament\Actions\Action;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Repeater\TableColumn;
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Support\Enums\IconSize;
use Filament\Support\Enums\Size;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

class OrderItemsRepeater
{
    protected const MAX_QUANTITY = 999;

    public static function getResetAction(): Action
    {
        return Action::make('reset')
            ->modalHeading(__('resources/order.messages.reset_confirmation'))
            ->modalDescription(__('resources/order.messages.reset_description'))
            ->requiresConfirmation()
            ->color('danger')
            ->action(fn (Set $set) => $set(
                'items',
                // SQL: SELECT id, name, price FROM products
                //      WHERE is_visible = 1
                //        AND category_id IN (SELECT id FROM categories WHERE is_visible = 1)
                Product::query()
                    ->select(['id', 'name', 'price'])
                    ->visible()
                    ->get()
                    ->map(fn (Product $product) => [
                        'product_id' => $product->id,
                        'product_name' => $product->name,
                        'qty' => 0,
                        'unit_price' => $product->price,
                    ])
                    ->toArray()
            ))
            ->disabled(fn (?Order $record) => $record?->status !== OrderStatus::New);
    }

    public static function getRepeater(): Repeater
    {
        return Repeater::make('items')
            ->disabled(fn (?Order $record, string $operation): bool => static::itemsAreLocked($record, $operation))
            ->relationship('items')
            ->table([
                TableColumn::make('Name'),
                TableColumn::make('Qty'),
                TableColumn::make('Price'),
            ])
            ->schema([
                static::getProductIdField(),
                static::getProductNameField(),
                static::getQuantityField(),
                static::getUnitPriceField(),
            ])
            ->extraItemActions(static::getExtraItemActions())
            ->mutateRelationshipDataBeforeFillUsing(static::keepItemWithQuantity(...))
            ->mutateRelationshipDataBeforeCreateUsing(static::keepItemWithQuantity(...))
            ->mutateRelationshipDataBeforeSaveUsing(static::keepItemWithQuantity(...))
            ->formatStateUsing(
                static fn (?array $state, ?Order $record): array => static::formatItemsState($state, $record)
            )
            ->minItems(1)
            ->addable(false)
            ->deletable(false)
            ->reorderable(false)
            ->hiddenLabel()
            ->collapsible()
            ->required()
            ->rules([
                /**
                 * @param  array<int, array<string, mixed>>|null  $value
                 */
                fn (): Closure => static function (string $attribute, $value, Closure $fail) {
                    static::validateItemsRepeater($attribute, $value, $fail);
                },
                /**
                 * @param  array<int, array<string, mixed>>|null  $value
                 */
                fn (): Closure => static function (string $attribute, $value, Closure $fail) {
                    static::validateInventoryAvailability($attribute, $value, $fail);
                },
            ]);
    }

    /**
     * Items can only be edited while the order is new (or being created).
     */
    protected static function itemsAreLocked(?Order $record, string $operation): bool
    {
        return $record?->status !== OrderStatus::New && $operation !== 'create';
    }

    /**
     * Drop items whose quantity is zero.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>|null
     */
    protected static function keepItemWithQuantity(array $data): ?array
    {
        return $data['qty'] > 0 ? $data : null;
    }

    protected static function validateItemsRepeater(string $_attribute, mixed $value, Closure $fail): void
    {
        $validator = app(OrderFormValidator::class);

        if (! $validator->validateItemsArray($value)) {
            $fail($validator->getItemsValidationMessage());
        }
    }

    protected static function validateInventoryAvailability(string $_attribute, mixed $value, Closure $fail): void
    {
        $validator = app(OrderFormValidator::class);

        if (! $validator->validateInventoryAvailability($value)) {
            $fail($validator->getInventoryValidationMessage());
        }
    }

    protected static function getProductIdField(): Hidden
    {
        return Hidden::make('product_id')
            ->distinct()
            ->validationMessages([
                'distinct' => __('resources/order.validation.duplicate_product'),
            ]);
    }

    protected static function getProductNameField(): TextInput
    {
        return TextInput::make('product_name')
            ->label(__('resources/order.item.product'))
            ->disabled()
            ->dehydrated(false);
    }

    protected static function getQuantityField(): TextInput
    {
        return TextInput::make('qty')
            ->label(__('resources/order.item.quantity'))
            ->inputMode('numeric')
            ->minValue(0)
            ->maxValue(static::MAX_QUANTITY)
            ->default(0)
            ->live(onBlur: true)
            ->prefixAction(
                Action::make('decrement')
                    ->iconButton()
                    ->icon('heroicon-s-minus')
                    ->iconSize(IconSize::Small)
                    ->size(Size::Small)
                    ->action(fn (Get $get, Set $set) => $set('qty', $get('qty') - 1))
                    ->disabled(fn (TextInput $component, Get $get) => $component->isDisabled() || $get('qty') <= 0),
                isInline: true
            )
            ->suffixAction(
                Action::make('increment')
                    ->iconButton()
                    ->icon('heroicon-s-plus')
                    ->iconSize(IconSize::Small)
                    ->size(Size::Small)
                    ->action(fn (Get $get, Set $set) => $set('qty', $get('qty') + 1))
                    ->disabled(fn (TextInput $component, Get $get) => $component->isDisabled() || $get('qty') >= static::MAX_QUANTITY),
                isInline: true
            )
            ->afterStateUpdated(function (Get $get, Set $set, $old) {
                if ($get('qty') < 0 || $get('qty') > static::MAX_QUANTITY) {
                    $set('qty', $old);
                }
            })
            ->extraInputAttributes(['class' => 'text-center'])
            ->required();
    }

    protected static function getUnitPriceField(): TextInput
    {
        return TextInput::make('unit_price')
            ->label(__('resources/order.item.unit_price'))
            ->disabled()
            ->dehydrated()
            ->numeric()
            ->required();
    }

    /** @return array<Action|Closure> */
    protected static function getExtraItemActions(): array
    {
        return [
            Action::make('resetQuantity')
                ->tooltip(__('resources/order.item.reset_qty'))
                ->icon('heroicon-m-arrow-path')
                ->color('warning')
                ->action(function (array $arguments, Repeater $component): void {
                    $items = $component->getState();

                    $items[$arguments['item']]['qty'] = 0;

                    $component->state($items);

                    $component->callAfterStateUpdated();
                })
                ->disabled(fn (?Order $record, string $operation): bool => static::itemsAreLocked($record, $operation)),

            Action::make('openProduct')
                ->tooltip(__('resources/order.item.open_product'))
                ->icon('heroicon-m-arrow-top-right-on-square')
                ->color('info')
                ->url(function (array $arguments, Repeater $component): ?string {
                    $itemData = $component->getItemStateSnapshot($arguments['item']);
                    $productId = $itemData['product_id'] ?? null;

                    if ($productId === null) {
                        return null;
                    }

                    return ProductResource::getUrl('view', ['record' => $productId]);
                }, shouldOpenInNewTab: true),
        ];
    }

    /**
     * @param  array<string,mixed>|null  $state
     * @return array<int, array<string,mixed>>
     */
    protected static function formatItemsState(?array $state, ?Order $record): array
    {
        $query = static::buildProductQuery($record);
        $byId = collect($state ?? [])->keyBy('product_id');

        return $query->get()
            ->map(fn (Product $product) => static::mapProductToItemUsingIndex($product, $byId))
            ->toArray();
    }

    /** @return Builder<Product> */
    protected static function buildProductQuery(?Order $record): Builder
    {
        // SQL: SELECT id, name, price FROM products
        //      WHERE (
        //          is_visible = 1
        //          AND category_id IN (SELECT id FROM categories WHERE is_visible = 1)
        //      )
        //      OR id IN (SELECT product_id FROM order_items WHERE order_id = :order_id)
        return Product::query()
            ->select(['id', 'name', 'price'])
            ->where(function ($query) use ($record) {
                $query->where(fn ($visible) => $visible->visible());

                if ($record !== null) {
                    $query->orWhereIn('id', $record->items()->select('product_id'));
                }
            });
    }

    /**
     * @param  Collection<int, array<string,mixed>>  $byId
     * @return array<string,mixed>
     */
    protected static function mapProductToItemUsingIndex(Product $product, Collection $byId): array
    {
        $existingItem = $byId->get($product->id);

        return [
            'product_id' => $product->id,
            'product_name' => $product->name,
            'qty' => (int) ($existingItem['qty'] ?? 0),
            'unit_price' => $existingItem['unit_price'] ?? $product->price,
        ];
    }
}
