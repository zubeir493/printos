<?php

namespace App\Filament\Exports;

use App\Filament\Support\PanelAccess;
use App\Models\JobOrder;
use App\Support\Money;
use Filament\Actions\Exports\ExportColumn;
use Filament\Actions\Exports\Exporter;
use Filament\Actions\Exports\Models\Export;
use Illuminate\Support\Number;

class JobOrderExporter extends Exporter
{
    use RunsExportsSynchronously;

    protected static ?string $model = JobOrder::class;

    public static function getColumns(): array
    {
        return [
            ExportColumn::make('name')->label('Work Item'),
            ExportColumn::make('quantity'),
            ExportColumn::make('produced_quantity'),
            ExportColumn::make('size'),
            ExportColumn::make('proforma.proforma_number')->label('Source Proforma'),
            ExportColumn::make('job_order_number')
                ->label('Job Order #'),
            ExportColumn::make('partner.name')
                ->label('Customer'),
            ExportColumn::make('job_type')
                ->label('Type'),
            ExportColumn::make('submission_date')
                ->label('Submission Date'),
            ...(PanelAccess::canViewJobPrices() ? [ExportColumn::make('subtotal')
                ->label('Subtotal ('.Money::suffix().')'),
                ExportColumn::make('tax_amount')
                    ->label('Tax Amount ('.Money::suffix().')'),
                ExportColumn::make('total')
                    ->label('Total ('.Money::suffix().')')] : []),
            ...(PanelAccess::canViewJobPayments() ? [ExportColumn::make('paid_amount')
                ->label('Paid Amount ('.Money::suffix().')'),
                ExportColumn::make('balance')
                    ->label('Balance ('.Money::suffix().')')] : []),
            ExportColumn::make('production_status')->label('Production status'),
            ExportColumn::make('fulfillment_status')->label('Fulfillment'),
            ExportColumn::make('production_started_at'),
            ExportColumn::make('materials_fully_issued_at'),
            ...(PanelAccess::canViewJobPayments() ? [ExportColumn::make('advance_paid')
                ->label('Advance Paid')
                ->getStateUsing(fn ($record) => $record->payments()->whereNull('voided_at')->exists() ? 'Yes' : 'No'),
                ExportColumn::make('advance_amount')
                    ->label('Advance Amount ('.Money::suffix().')')] : []),
            ExportColumn::make('production_mode'),
        ];
    }

    public static function getCompletedNotificationBody(Export $export): string
    {
        $body = 'Your job order export has completed and '.Number::format($export->successful_rows).' '.str('row')->plural($export->successful_rows).' exported.';

        if ($failedRowsCount = $export->getFailedRowsCount()) {
            $body .= ' '.Number::format($failedRowsCount).' '.str('row')->plural($failedRowsCount).' failed to export.';
        }

        return $body;
    }
}
