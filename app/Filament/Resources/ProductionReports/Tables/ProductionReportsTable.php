<?php

namespace App\Filament\Resources\ProductionReports\Tables;

use App\Filament\Resources\ProductionReports\Actions\ProductionReportActions;
use App\Filament\Tables\Filters\DateRangeFilter;
use App\Models\ProductionReport;
use App\Services\Production\ProductionReportWorkflowService;
use App\Services\Production\ProductionTimeCalculator;
use Filament\Actions\BulkActionGroup;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;

class ProductionReportsTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->deferLoading()
            ->columns([
                TextColumn::make('productionPlan.id')
                    ->label('Production Plan')
                    ->formatStateUsing(fn (ProductionReport $record): string => $record->productionPlan?->week_start && $record->productionPlan?->week_end
                        ? "Plan: {$record->productionPlan->week_start->format('M d')} - {$record->productionPlan->week_end->format('M d')}"
                        : "Plan #{$record->production_plan_id}")
                    ->searchable()
                    ->sortable(),
                TextColumn::make('created_at')
                    ->dateTime()
                    ->sortable(),
                TextColumn::make('status')
                    ->badge()
                    ->color(fn (string $state): string => match ($state) {
                        'draft' => 'gray',
                        'submitted' => 'success',
                        default => 'gray',
                    }),
                TextColumn::make('adherence')
                    ->label('Adherence')
                    ->state(fn (ProductionReport $record): string => number_format(app(ProductionReportWorkflowService::class)->summary($record)['adherence']['adherence_percent'], 1).'%'),
                TextColumn::make('downtime')
                    ->label('Downtime')
                    ->state(function (ProductionReport $record): string {
                        $minutes = (int) collect(app(ProductionReportWorkflowService::class)->summary($record)['downtime_breakdown'])->sum('minutes');

                        return ProductionTimeCalculator::formatMinutes($minutes);
                    }),
                TextColumn::make('carry_over')
                    ->label('Carry-Over')
                    ->badge()
                    ->state(fn (ProductionReport $record): int => count(app(ProductionReportWorkflowService::class)->summary($record)['carry_over_items']))
                    ->color(fn (int $state): string => $state > 0 ? 'warning' : 'success'),
            ])
            ->filters([
                DateRangeFilter::make('created_date_range', 'created_at', 'Created date'),

                SelectFilter::make('status')
                    ->options([
                        'draft' => 'Draft',
                        'submitted' => 'Submitted',
                    ]),
            ])
            ->recordActions([
                ProductionReportActions::make(),
            ])
            ->toolbarActions([
                BulkActionGroup::make([]),
            ]);
    }
}
