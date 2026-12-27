<?php

namespace App\Filament\Resources\ProductionPlans\Pages;

use App\Filament\Resources\ProductionPlans\ProductionPlanResource;
use App\Filament\Resources\ProductionReports\ProductionReportResource;
use App\Models\ProductionReport;
use App\Services\Production\ProductionReportWorkflowService;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Actions\EditAction;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ViewRecord;

class ViewProductionPlan extends ViewRecord
{
    protected static string $resource = ProductionPlanResource::class;

    protected function getHeaderActions(): array
    {
        return [
            ActionGroup::make([
                Action::make('approve')
                    ->label('Approve Plan')
                    ->icon('heroicon-o-check-circle')
                    ->color('gray')
                    ->visible(fn ($record): bool => $record?->status === 'draft')
                    ->requiresConfirmation()
                    ->action(function ($record): void {
                        $record->update(['status' => 'approved']);
                        $report = app(ProductionReportWorkflowService::class)->generateFromPlan($record);
                        $this->record->refresh();

                        Notification::make()
                            ->title('Production plan approved')
                            ->body('Weekly report pre-filled from this plan.')
                            ->actions([
                                Action::make('open_report')
                                    ->label('Open Weekly Report')
                                    ->url(ProductionReportResource::getUrl('edit', ['record' => $report])),
                            ])
                            ->success()
                            ->send();
                    }),
                Action::make('report_week')
                    ->label('Generate Weekly Report')
                    ->icon('heroicon-o-clipboard-document-check')
                    ->color('gray')
                    ->visible(fn ($record): bool => $record !== null && $record->status === 'approved' && ! ProductionReport::where('production_plan_id', $record->id)->exists())
                    ->action(function ($record): void {
                        $report = app(ProductionReportWorkflowService::class)->generateFromPlan($record);

                        Notification::make()
                            ->title('Production report generated')
                            ->success()
                            ->send();

                        $this->redirect(ProductionReportResource::getUrl('edit', ['record' => $report]));
                    }),
                EditAction::make()
                    ->color('gray'),
            ]),
        ];
    }
}
