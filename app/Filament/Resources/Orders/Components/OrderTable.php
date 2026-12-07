<?php

namespace App\Filament\Resources\Orders\Components;

use App\Enums\OrderStatus;
use App\Enums\OrderTotalRange;
use App\Models\Order;
use App\Services\Payments\PaymentSettlementService;
use Barryvdh\DomPDF\Facade\Pdf;
use Carbon\Carbon;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Actions\BulkActionGroup;
use Filament\Actions\DeleteBulkAction;
use Filament\Actions\EditAction;
use Filament\Forms\Components\DatePicker;
use Filament\Tables\Columns\Column;
use Filament\Tables\Columns\Summarizers\Sum;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\BaseFilter;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Filters\TrashedFilter;
use Filament\Tables\Grouping\Group;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Blade;

class OrderTable
{
    /** @return array<Column> */
    public static function getColumns(): array
    {
        return [
            static::getNumberColumn(),
            static::getCustomerNameColumn(),
            static::getStatusColumn(),
            static::getTotalPriceColumn(),
            static::getCreatedAtColumn(),
        ];
    }

    protected static function getNumberColumn(): TextColumn
    {
        return TextColumn::make('number')
            ->label(__('resources/order.number'))
            ->searchable()
            ->sortable();
    }

    protected static function getCustomerNameColumn(): TextColumn
    {
        return TextColumn::make('customer.name')
            ->label(__('resources/order.customer'))
            ->searchable()
            ->sortable()
            ->toggleable();
    }

    protected static function getStatusColumn(): TextColumn
    {
        return TextColumn::make('status')
            ->badge()
            ->label(__('resources/order.status'));
    }

    protected static function getTotalPriceColumn(): TextColumn
    {
        return TextColumn::make('total_price')
            ->label(__('resources/order.total'))
            ->searchable()
            ->sortable()
            ->summarize([
                Sum::make()
                    ->money('IDR', 100),
            ])
            ->money('IDR');
    }

    protected static function getCreatedAtColumn(): TextColumn
    {
        return TextColumn::make('created_at')
            ->label(__('resources/order.date'))
            ->date(timezone: 'Asia/Jakarta')
            ->dateTimeTooltip(timezone: 'Asia/Jakarta')
            ->sortable()
            ->toggleable();
    }

    /** @return array<BaseFilter> */
    public static function getFilters(): array
    {
        return [
            TrashedFilter::make(),
            static::getCreatedAtFilter(),
            SelectFilter::make('status')
                ->options(OrderStatus::class)
                ->multiple()
                ->label(__('resources/order.status')),
        ];
    }

    protected static function getCreatedAtFilter(): Filter
    {
        return Filter::make('created_at')
            ->form([
                DatePicker::make('created_from')
                    ->label(__('resources/order.filters.created_from'))
                    ->placeholder(fn ($state): string => 'Dec 18, ' . now()->subYear()->format('Y')),
                DatePicker::make('created_until')
                    ->label(__('resources/order.filters.created_until'))
                    ->placeholder(fn ($state): string => now()->format('M d, Y')),
            ])
            // SQL: WHERE DATE(created_at) >= ':created_from' AND DATE(created_at) <= ':created_until'
            ->query(
                callback: fn (Builder $query, array $data): Builder => $query
                    ->when(
                        $data['created_from'] ?? null,
                        // SQL: AND DATE(created_at) >= ':created_from'
                        fn (Builder $query, $date): Builder => $query->whereDate('created_at', '>=', $date),
                    )
                    ->when(
                        $data['created_until'] ?? null,
                        // SQL: AND DATE(created_at) <= ':created_until'
                        fn (Builder $query, $date): Builder => $query->whereDate('created_at', '<=', $date),
                    )
            )
            ->indicateUsing(fn (array $data): array => static::generateDateFilterIndicators($data));
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, string>
     */
    protected static function generateDateFilterIndicators(array $data): array
    {
        $indicators = [];
        if (! empty($data['created_from'])) {
            $indicators['created_from'] = __('resources/order.filters.created_from') . ' ' . Carbon::parse($data['created_from'])->toFormattedDateString();
        }
        if (! empty($data['created_until'])) {
            $indicators['created_until'] = __('resources/order.filters.created_until') . ' ' . Carbon::parse($data['created_until'])->toFormattedDateString();
        }

        return $indicators;
    }

    /** @return array<ActionGroup> */
    public static function getActions(): array
    {
        return [
            ActionGroup::make([
                EditAction::make(),
                static::getPdfAction(),
            ]),
        ];
    }

    public static function getPdfAction(): Action
    {
        return Action::make('pdf')
            ->label(__('resources/order.actions.pdf'))
            ->color('success')
            ->icon('heroicon-o-arrow-down-tray')
            ->action(function (Order $record) {
                $record = $record->load('customer', 'items.product', 'payments');
                // Sanitize the order number to prevent issues with special characters in filename
                $safeNumber = preg_replace('/[^A-Za-z0-9\-]/', '', $record->number);
                $filename = 'INVOICE-' . $safeNumber . '-' . $record->created_at?->format('d-m-Y') . '.pdf';

                return response()->streamDownload(function () use ($record) {
                    echo Pdf::loadHtml(
                        Blade::render('invoice', static::buildInvoiceViewData($record))
                    )->stream();
                }, $filename);
            })
            ->hidden(fn (Order $record): bool => $record->status !== OrderStatus::Completed);
    }

    /**
     * Prepare the data the invoice (nota) view needs, so the view only
     * displays pre-computed values instead of resolving services itself.
     *
     * Public so tests that render the view directly (outside getPdfAction())
     * can reuse this exact production code path instead of recomputing the
     * same values themselves (Batch 2-J).
     *
     * @return array{order: Order, paidAmount: float, changeAmount: float}
     */
    public static function buildInvoiceViewData(Order $record): array
    {
        $paymentSettlementService = app(PaymentSettlementService::class);

        return [
            'order' => $record,
            // getPaidAmount()/getChangeAmount() return raw cents (SQL sum,
            // bypassing the Eloquent MoneyCast); divide by 100 for display,
            // same as the view used to do right after @inject.
            'paidAmount' => $paymentSettlementService->getPaidAmount($record) / 100,
            'changeAmount' => $paymentSettlementService->getChangeAmount($record) / 100,
        ];
    }

    /** @return array<BulkActionGroup> */
    public static function getBulkActions(): array
    {
        return [
            BulkActionGroup::make([
                DeleteBulkAction::make(),
            ]),
        ];
    }

    /** @return array<Group> */
    public static function getGroups(): array
    {
        return [
            Group::make('created_at')
                ->label(__('resources/order.date'))
                ->date()
                ->titlePrefixedWithLabel(false)
                ->collapsible(),
            static::getTotalPriceRangeGroup(),
        ];
    }

    protected static function getTotalPriceRangeGroup(): Group
    {
        return Group::make('total_price')
            ->label(__('resources/order.total'))
            ->titlePrefixedWithLabel(false)
            ->getKeyFromRecordUsing(
                fn (Order $record): string => OrderTotalRange::fromAmount((float) $record->total_price)->value
            )
            ->getTitleFromRecordUsing(
                fn (Order $record): string => OrderTotalRange::fromAmount((float) $record->total_price)->label()
            )
            // Default sort by total_price asc/desc already buckets records
            // into contiguous ranges; kept explicit so the group's order
            // intentionally follows the table's chosen sort direction.
            ->orderQueryUsing(
                fn (Builder $query, string $direction): Builder => $query->orderBy('total_price', $direction)
            )
            ->scopeQueryByKeyUsing(function (Builder $query, ?string $key): Builder {
                $range = OrderTotalRange::tryFrom((string) $key);

                if ($range === null) {
                    return $query;
                }

                // total_price is stored in cents (MoneyCast); the Eloquent
                // accessor divides by 100, so the raw column needs the
                // rupiah bounds multiplied back by 100 for this SQL-level
                // comparison.
                return $query
                    ->when(
                        $range->lowerBound() !== null,
                        fn (Builder $query): Builder => $query->where('total_price', '>=', $range->lowerBound() * 100),
                    )
                    ->when(
                        $range->upperBound() !== null,
                        fn (Builder $query): Builder => $query->where('total_price', '<', $range->upperBound() * 100),
                    );
            })
            ->collapsible();
    }
}
