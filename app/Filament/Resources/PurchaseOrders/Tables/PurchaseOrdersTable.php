<?php

namespace App\Filament\Resources\PurchaseOrders\Tables;

use App\Filament\Exports\PurchaseOrderExporter;
use App\Filament\Resources\PurchaseOrders\Actions\PurchaseOrderActions;
use App\Filament\Support\PanelAccess;
use App\Filament\Tables\Filters\DateRangeFilter;
use App\Models\Partner;
use App\Models\Payment;
use App\Models\PurchaseOrder;
use App\Support\Money;
use App\Support\Permissions;
use Filament\Actions\BulkActionGroup;
use Filament\Actions\ExportBulkAction;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

class PurchaseOrdersTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->deferLoading()
            ->columns([
                TextColumn::make('po_number')
                    ->label('PO #')
                    ->searchable()
                    ->sortable()
                    ->weight('bold')
                    ->color('primary')
                    ->description(fn ($record) => $record->partner?->name),
                TextColumn::make('payment_progress')
                    ->label('Payment Progress')
                    ->getStateUsing(function ($record) {
                        $total = $record->payableTotal();
                        $paid = $record->paid_amount ?? 0;

                        if ($total == 0) {
                            return 'N/A';
                        }

                        $percentage = round(($paid / $total) * 100, 1);

                        return "{$percentage}% (".Money::format($paid).'/'.Money::format($total).')';
                    })
                    ->description(function ($record) {
                        $balance = $record->balance ?? 0;

                        return $balance > 0 ? 'Balance: '.Money::format($balance) : 'Paid in full';
                    })
                    ->color(function ($record) {
                        $total = $record->payableTotal();
                        $paid = $record->paid_amount ?? 0;

                        if ($total == 0) {
                            return 'gray';
                        }

                        $percentage = ($paid / $total) * 100;

                        if ($percentage >= 100) {
                            return 'success';
                        }

                        if ($percentage >= 50) {
                            return 'warning';
                        }

                        return 'danger';
                    }),
                TextColumn::make('status')
                    ->badge()
                    ->color(fn (string $state): string => match ($state) {
                        'draft' => 'gray',
                        'approved' => 'info',
                        'received' => 'success',
                        'cancelled' => 'danger',
                    })
                    ->formatStateUsing(fn (string $state): string => match ($state) {
                        'draft' => 'Draft',
                        'approved' => 'Approved',
                        'received' => 'Received',
                        'cancelled' => 'Cancelled',
                    }),
                TextColumn::make('order_date')
                    ->label('Date')
                    ->date()
                    ->sortable(),
            ])
            ->filters([
                DateRangeFilter::make('order_date_range', 'order_date', 'Order date'),

                SelectFilter::make('status')
                    ->label('Status')
                    ->options([
                        'draft' => 'Draft',
                        'approved' => 'Approved',
                        'received' => 'Received',
                        'cancelled' => 'Cancelled',
                    ]),
                SelectFilter::make('partner_id')
                    ->label('Supplier')
                    ->options(fn (): array => Partner::query()
                        ->where('is_supplier', true)
                        ->orderBy('name')
                        ->pluck('name', 'id')
                        ->all()),
                Filter::make('open')
                    ->label('Open purchase orders')
                    ->query(fn (Builder $query): Builder => $query->whereIn('status', ['draft', 'approved']))
                    ->toggle(),
                Filter::make('unpaid')
                    ->label('Unpaid Only')
                    ->query(fn (Builder $query): Builder => $query->where(
                        Payment::query()
                            ->selectRaw('COALESCE(SUM(amount), 0)')
                            ->whereColumn('payable_id', 'purchase_orders.id')
                            ->where('payable_type', (new PurchaseOrder)->getMorphClass())
                            ->whereNull('voided_at'),
                        '<',
                        DB::raw('CASE WHEN short_close_subtotal IS NULL THEN total ELSE ROUND(short_close_subtotal + COALESCE(short_close_tax, 0), 2) END'),
                    ))
                    ->toggle(),
            ])
            ->defaultSort('order_date', 'desc')
            ->recordActions([
                PurchaseOrderActions::make(),
            ])
            ->bulkActions([
                BulkActionGroup::make([
                    ExportBulkAction::make()
                        ->exporter(PurchaseOrderExporter::class)
                        ->visible(fn () => Permissions::allows('purchase-orders', 'exportBulk', PanelAccess::legacyRoleIs('admin', 'operations'))),
                ]),
            ]);
    }
}
