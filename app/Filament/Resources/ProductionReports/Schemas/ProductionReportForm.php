<?php

namespace App\Filament\Resources\ProductionReports\Schemas;

use App\Models\ProductionPlanItem;
use App\Models\ProductionReport;
use App\Models\ProductionReportItem;
use App\Services\Production\ProductionReportWorkflowService;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Placeholder;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Components\View;
use Filament\Schemas\Schema;
use Illuminate\Database\Eloquent\Builder;

class ProductionReportForm
{
    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->components([
                Section::make('Report Details')
                    ->schema([
                        Grid::make(2)
                            ->schema([
                                Placeholder::make('production_plan')
                                    ->label('Production Plan')
                                    ->content(fn ($record): string => $record?->productionPlan?->week_start && $record?->productionPlan?->week_end
                                        ? $record->productionPlan->week_start->format('M d, Y').' - '.$record->productionPlan->week_end->format('M d, Y')
                                        : 'Not assigned'),
                                Placeholder::make('status_display')
                                    ->label('Status')
                                    ->content(fn ($record): string => ucfirst($record?->status ?? 'draft')),
                            ]),
                        Hidden::make('production_plan_id')->dehydrated(),
                        Hidden::make('status')->default('draft')->dehydrated(),
                    ])
                    ->compact()
                    ->columnSpanFull(),
                View::make('filament.resources.production-reports.reflection-summary')
                    ->viewData(function (?ProductionReport $record, Get $get): array {
                        if (! $record) {
                            return ['summary' => [
                                'adherence' => ['total_items' => 0, 'completed_items' => 0, 'adherence_percent' => 0.0, 'planned_sheets' => 0.0, 'actual_sheets' => 0.0, 'sheet_variance' => 0.0],
                                'machine_efficiency' => [],
                                'downtime_breakdown' => [],
                                'waste_summary' => ['planned_waste' => 0.0, 'actual_waste' => 0.0, 'variance' => 0.0],
                                'carry_over_items' => [],
                            ]];
                        }

                        $service = app(ProductionReportWorkflowService::class);
                        $machines = $get('machines');

                        return [
                            'summary' => is_array($machines)
                                ? $service->summaryFromFormState($record, $machines)
                                : $service->summary($record),
                        ];
                    })
                    ->columnSpanFull(),
                Repeater::make('machines')
                    ->label('Machine Reports')
                    ->relationship(modifyQueryUsing: fn (Builder $query): Builder => $query->with('productionPlanMachine.machine'))
                    ->schema([
                        Placeholder::make('machine_name')
                            ->label('Machine')
                            ->content(fn ($record): string => $record?->productionPlanMachine?->machine?->name ?? 'Machine'),
                        Repeater::make('items')
                            ->label('Production Records')
                            ->relationship(modifyQueryUsing: fn (Builder $query): Builder => $query->with(['productionPlanItem.jobOrder', 'productionPlanItem.jobOrderComponent']))
                            ->schema([
                                Hidden::make('production_plan_item_id')->dehydrated(),
                                Placeholder::make('job_order_task')
                                    ->label('Job & Component')
                                    ->content(function (?ProductionReportItem $record): string {
                                        $planItem = $record?->productionPlanItem;
                                        if (! $planItem) {
                                            return 'Task';
                                        }
                                        $label = ($planItem->jobOrder?->job_order_number ?? '').' · '.($planItem->jobOrder?->name ?? 'Task');
                                        if ($planItem->jobOrderComponent) {
                                            $label .= ' — '.$planItem->jobOrderComponent->name;
                                        }
                                        if ($planItem->operation_type) {
                                            $label .= ' ('.(ProductionPlanItem::OPERATION_TYPES[$planItem->operation_type] ?? str($planItem->operation_type)->headline()->value()).')';
                                        }

                                        return trim($label, ' ·');
                                    })
                                    ->columnSpan(['default' => 4, 'lg' => 2]),
                                Toggle::make('ran_as_planned')
                                    ->label('Ran as Planned')
                                    ->dehydrated(false)
                                    ->live()
                                    ->afterStateUpdated(function (bool $state, Get $get, Set $set, ?ProductionReportItem $record): void {
                                        if (! $state) {
                                            return;
                                        }
                                        $planItem = $record?->productionPlanItem
                                            ?? ProductionPlanItem::query()->find($get('production_plan_item_id'));
                                        if (! $planItem) {
                                            return;
                                        }
                                        $set('actual_quantity', (float) $planItem->planned_quantity);
                                        $set('actual_waste_sheets', (float) $planItem->planned_waste_sheets);
                                        $set('plates_used', (int) $planItem->planned_plates);
                                        $set('rounds', (int) $planItem->planned_rounds);
                                        $set('actual_minutes', (int) $planItem->planned_minutes);
                                        $set('is_completed', true);
                                    })
                                    ->columnSpan(1),
                                Toggle::make('is_completed')
                                    ->label('Completed')
                                    ->live()
                                    ->columnSpan(1),
                                TextInput::make('actual_quantity')
                                    ->label('Actual Qty / Sheets')
                                    ->numeric()
                                    ->minValue(0)
                                    ->default(0)
                                    ->required()
                                    ->live(onBlur: true)
                                    ->suffix(fn (?ProductionReportItem $record): string => '/ '.number_format((float) ($record?->productionPlanItem?->planned_quantity ?? 0), 0))
                                    ->columnSpan(1),
                                TextInput::make('actual_waste_sheets')
                                    ->label('Actual Waste')
                                    ->numeric()
                                    ->minValue(0)
                                    ->default(0)
                                    ->live(onBlur: true)
                                    ->suffix(fn (?ProductionReportItem $record): string => '/ '.number_format((float) ($record?->productionPlanItem?->planned_waste_sheets ?? 0), 0))
                                    ->columnSpan(1),
                                TextInput::make('plates_used')
                                    ->label('Plates')
                                    ->integer()
                                    ->minValue(0)
                                    ->default(0)
                                    ->suffix(fn (?ProductionReportItem $record): string => '/ '.(int) ($record?->productionPlanItem?->planned_plates ?? 0))
                                    ->columnSpan(1),
                                TextInput::make('rounds')
                                    ->label('Passes')
                                    ->integer()
                                    ->minValue(0)
                                    ->default(0)
                                    ->suffix(fn (?ProductionReportItem $record): string => '/ '.(int) ($record?->productionPlanItem?->planned_rounds ?? 0))
                                    ->columnSpan(1),
                                TextInput::make('actual_minutes')
                                    ->label('Actual Time (min)')
                                    ->integer()
                                    ->minValue(0)
                                    ->default(0)
                                    ->live(onBlur: true)
                                    ->suffix(fn (?ProductionReportItem $record): string => '/ '.(int) ($record?->productionPlanItem?->planned_minutes ?? 0))
                                    ->columnSpan(1),
                                TextInput::make('downtime_minutes')
                                    ->label('Downtime (min)')
                                    ->integer()
                                    ->minValue(0)
                                    ->default(0)
                                    ->live(onBlur: true)
                                    ->columnSpan(1),
                                Select::make('downtime_reason')
                                    ->label('Downtime Reason')
                                    ->options(ProductionReportItem::DOWNTIME_REASONS)
                                    ->live()
                                    ->columnSpan(1),
                                DatePicker::make('date')
                                    ->label('Run Date')
                                    ->required()
                                    ->default(now())
                                    ->columnSpan(1),
                            ])
                            ->columns(4)
                            ->addable(false)
                            ->deletable(false)
                            ->compact()
                            ->columnSpanFull()
                            ->addActionLabel(''),
                    ])
                    ->addable(false)
                    ->deletable(false)
                    ->columnSpanFull()
                    ->addActionLabel(''),
            ])->columns(7);
    }
}
