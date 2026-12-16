<?php

namespace App\Filament\Exports;

use App\Models\GoodsReceipt;
use App\Support\DateTimeDisplay;
use Filament\Actions\Exports\ExportColumn;
use Filament\Actions\Exports\Exporter;
use Filament\Actions\Exports\Models\Export;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Number;

class GoodsReceiptExporter extends Exporter
{
    use RunsExportsSynchronously;

    protected static ?string $model = GoodsReceipt::class;

    public static function modifyQuery(Builder $query): Builder
    {
        return $query
            ->with(['purchaseOrder', 'supplier', 'warehouse', 'supplierBill'])
            ->withCount('items')
            ->withSum('items', 'quantity_received');
    }

    public static function getColumns(): array
    {
        return [
            ExportColumn::make('id')
                ->label('ID'),
            ExportColumn::make('receipt_number')
                ->label('Receipt Number'),
            ExportColumn::make('source')
                ->label('Source')
                ->state(fn (GoodsReceipt $record): string => $record->sourceLabel()),
            ExportColumn::make('purchaseOrder.po_number')
                ->label('PO Number'),
            ExportColumn::make('supplier.name')
                ->label('Supplier'),
            ExportColumn::make('source_reference')
                ->label('Reference'),
            ExportColumn::make('warehouse.name')
                ->label('Warehouse'),
            ExportColumn::make('receipt_date')
                ->label('Receipt Date')
                ->formatStateUsing(fn (mixed $state): ?string => DateTimeDisplay::dateOrDateTime($state)),
            ExportColumn::make('status')
                ->label('Status')
                ->formatStateUsing(fn (string $state, GoodsReceipt $record): string => $record->reversed_at ? 'Reversed' : ucfirst($state)),
            ExportColumn::make('items_count')
                ->label('Items')
                ->state(fn (GoodsReceipt $record): int => (int) ($record->items_count ?? $record->items()->count())),
            ExportColumn::make('total_quantity')
                ->label('Total Quantity')
                ->state(fn (GoodsReceipt $record): string => number_format((float) ($record->items_sum_quantity_received ?? $record->items()->sum('quantity_received')), 2, '.', '')),
            ExportColumn::make('posted_at')
                ->label('Posted At')
                ->formatStateUsing(fn (mixed $state): ?string => DateTimeDisplay::dateOrDateTime($state)),
            ExportColumn::make('reversed_at')
                ->label('Reversed At')
                ->formatStateUsing(fn (mixed $state): ?string => DateTimeDisplay::dateOrDateTime($state)),
            ExportColumn::make('reversal_reason')
                ->label('Reversal Reason'),
            ExportColumn::make('supplierBill.invoice_number')
                ->label('Matched Bill'),
        ];
    }

    public static function getCompletedNotificationBody(Export $export): string
    {
        $body = 'Your goods receipt export has completed and '.Number::format($export->successful_rows).' '.str('row')->plural($export->successful_rows).' exported.';

        if ($failedRowsCount = $export->getFailedRowsCount()) {
            $body .= ' '.Number::format($failedRowsCount).' '.str('row')->plural($failedRowsCount).' failed to export.';
        }

        return $body;
    }
}
