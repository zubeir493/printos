<?php

namespace App\Filament\Resources\ProductionPlans\Pages;

use App\Filament\Resources\ProductionPlans\ProductionPlanResource;
use App\Filament\Resources\ProductionReports\ProductionReportResource;
use App\Services\Production\ProductionReportWorkflowService;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Actions\DeleteAction;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\EditRecord;

class EditProductionPlan extends EditRecord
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
                        $this->refreshFormData(['status']);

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
                DeleteAction::make(),
            ]),
        ];
    }
}
