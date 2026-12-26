<?php

namespace App\Filament\Resources\SalesOrders\Tables;

use App\Filament\Exports\SalesOrderExporter;
use App\Filament\Resources\SalesOrders\Actions\SalesOrderActions;
use App\Filament\Support\PanelAccess;
use App\Filament\Tables\Filters\DateRangeFilter;
use App\Models\SalesOrder;
use App\Models\Warehouse;
use App\Support\Money;
use App\Support\Permissions;
use Filament\Actions\BulkActionGroup;
use Filament\Actions\ExportBulkAction;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;

class SalesOrdersTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->deferLoading()
            ->columns([
                TextColumn::make('order_number')
                    ->label('Sales Order')
                    ->searchable()
                    ->sortable()
                    ->description(fn ($record) => $record->partner?->name)
                    ->weight('bold')
                    ->color('primary'),
                TextColumn::make('payment_mode')
                    ->label('Settlement')
                    ->badge()
                    ->formatStateUsing(fn (string $state): string => $state === 'cash' ? 'Paid now' : 'Credit')
                    ->color(fn (string $state): string => $state === 'cash' ? 'success' : 'warning')
                    ->description(fn ($record): ?string => $record->payment_mode === 'cash'
                        ? match ($record->payment_method) {
                            'bank', 'bank_transfer' => 'Bank Transfer',
                            'cheque', 'check' => 'Cheque',
                            default => 'Cash',
                        }
                        : 'Receivable'),
                TextColumn::make('paid_amount')
                    ->label('Payment Progress')
                    ->state(fn ($record) => Money::format($record->paid_amount).'/'.Money::format($record->total))
                    ->color(fn ($record) => $record->balance > 0 ? 'warning' : 'success')
                    ->description(fn ($record) => $record->payments_count > 0
                        ? $record->payments_count.' payment(s)'
                        : 'No payments'),
                TextColumn::make('payment_status')->badge(),
                TextColumn::make('status')
                    ->badge()
                    ->formatStateUsing(fn (?string $state): string => SalesOrder::statusLabel($state))
                    ->color(fn ($state) => match ($state) {
                        SalesOrder::STATUS_DEPOSIT_RECEIVED => 'warning',
                        SalesOrder::STATUS_SUBMITTED => 'info',
                        SalesOrder::STATUS_COMPLETED => 'success',
                        SalesOrder::STATUS_VOID => 'danger',
                        default => 'gray',
                    }),
                TextColumn::make('order_date')
                    ->date()
                    ->sortable(),
            ])
            ->filters([
                DateRangeFilter::make('order_date_range', 'order_date', 'Order date'),

                SelectFilter::make('status')
                    ->options(SalesOrder::statusOptions()),
                SelectFilter::make('payment_mode')
                    ->label('Settlement')
                    ->options([
                        'cash' => 'Paid now',
                        'credit' => 'Credit',
                    ]),
                SelectFilter::make('warehouse_id')
                    ->label('Warehouse')
                    ->options(Warehouse::orderBy('name')->pluck('name', 'id')->all()),
            ])
            ->defaultSort('order_date', 'desc')
            ->recordActions([
                SalesOrderActions::make(),
            ])
            ->bulkActions([
                BulkActionGroup::make([
                    ExportBulkAction::make()
                        ->exporter(SalesOrderExporter::class)
                        ->visible(fn () => Permissions::allows('sales-orders', 'exportBulk', PanelAccess::canManageSalesOrders())),
                ]),
            ]);
    }
}
