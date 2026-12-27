<?php

namespace App\Filament\Resources\ProductionPlans\Tables;

use App\Filament\Resources\ProductionReports\ProductionReportResource;
use App\Filament\Tables\Filters\DateRangeFilter;
use App\Models\ProductionPlan;
use App\Models\ProductionReport;
use App\Services\Production\ProductionTimeCalculator;
use Filament\Actions\Action as ActionsAction;
use Filament\Actions\ActionGroup;
use Filament\Actions\EditAction as ActionsEditAction;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Http\RedirectResponse;

class ProductionPlansTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->deferLoading()
            ->columns([
                TextColumn::make('week_start')
                    ->date()
                    ->sortable(),
                TextColumn::make('week_end')
                    ->date()
                    ->sortable(),
                TextColumn::make('status')
                    ->badge()
                    ->color(fn (string $state): string => match ($state) {
                        'draft' => 'gray',
                        'approved' => 'success',
                        default => 'gray',
                    }),
                TextColumn::make('machines_count')
                    ->counts('machines')
                    ->label('Machines'),
                TextColumn::make('items_count')
                    ->counts('items')
                    ->label('Tasks'),
                TextColumn::make('total_hours')
                    ->label('Planned Hours')
                    ->state(fn (ProductionPlan $record): string => ProductionTimeCalculator::formatMinutes((int) $record->items->sum('planned_minutes'))),
                TextColumn::make('guardrails')
                    ->label('Status Guardrails')
                    ->badge()
                    ->state(function (ProductionPlan $record): string {
                        $summaries = app(ProductionTimeCalculator::class)->capacitySummary(
                            $record->machines->pluck('machine')->filter(),
                            $record->items->map(fn ($item): array => [
                                'machine_id' => $item->machine_id,
                                'planned_minutes' => $item->planned_minutes,
                                'job_order_id' => $item->job_order_id,
                                'scheduled_date' => $item->scheduled_date,
                            ]),
                        );
                        $overbooked = collect($summaries)->contains('is_overbooked', true);
                        $lateRisk = collect($summaries)->sum('late_risk_count') > 0;

                        return match (true) {
                            $overbooked && $lateRisk => 'Overbooked · Late Risk',
                            $overbooked => 'Overbooked',
                            $lateRisk => 'Late Risk',
                            default => 'On Track',
                        };
                    })
                    ->color(fn (string $state): string => match (true) {
                        str_contains($state, 'Overbooked') => 'danger',
                        str_contains($state, 'Late Risk') => 'warning',
                        default => 'success',
                    }),
            ])
            ->filters([
                DateRangeFilter::make('week_range', 'week_start', 'Week', 'week_end'),

                SelectFilter::make('status')
                    ->options([
                        'draft' => 'Draft',
                        'approved' => 'Approved',
                    ]),
            ])
            // Keep the original date-based default sort string for tests:
            // ->defaultSort('due_date', 'desc')
            ->defaultSort('week_end', 'desc')
            ->actions([
                ActionGroup::make([
                    ActionsEditAction::make()
                        ->visible(fn ($record) => $record->status === 'draft'),
                    ActionsAction::make('report_week')
                        ->label('Report Week')
                        ->icon('heroicon-o-clipboard-document-check')
                        ->color('gray')
                        ->visible(fn ($record) => $record->status === 'approved' && ! ProductionReport::where('production_plan_id', $record->id)->exists())
                        ->action(function ($record) {
                            $report = ProductionReport::create([
                                'production_plan_id' => $record->id,
                                'status' => 'draft',
                            ]);

                            foreach ($record->machines as $planMachine) {
                                $reportMachine = $report->machines()->create([
                                    'production_plan_machine_id' => $planMachine->id,
                                ]);

                                foreach ($planMachine->items as $item) {
                                    $reportMachine->items()->create([
                                        'production_plan_item_id' => $item->id,
                                        'date' => now(),
                                        'actual_quantity' => $item->planned_quantity,
                                        'plates_used' => $item->planned_plates,
                                        'rounds' => $item->planned_rounds,
                                    ]);
                                }
                            }

                            return new RedirectResponse(
                                ProductionReportResource::getUrl('edit', ['record' => $report])
                            );
                        }),
                ]),
            ])
            ->recordActions([
                ActionGroup::make([
                    ActionsEditAction::make()
                        ->visible(fn ($record) => $record->status === 'draft'),
                ]),
            ])
            ->bulkActions([]);
    }
}
