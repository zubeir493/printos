<?php

namespace App\Filament\Resources\ProductionReports\Actions;

use App\Filament\Resources\ProductionPlans\ProductionPlanResource;
use App\Models\ProductionReport;
use App\Services\Production\ProductionReportWorkflowService;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Notifications\Notification;
use Illuminate\Validation\ValidationException;

class ProductionReportActions
{
    public static function make(bool $includeDelete = false): ActionGroup
    {
        return ActionGroup::make(array_filter([
            self::submit(),
            self::carryOver(),
            self::edit(),
            $includeDelete ? self::delete() : null,
        ]));
    }

    public static function submit(): Action
    {
        return Action::make('submit')
            ->label('Submit Report')
            ->icon('heroicon-o-check-circle')
            ->color('gray')
            ->requiresConfirmation()
            ->visible(fn (ProductionReport $record): bool => $record->status === 'draft')
            ->action(function (ProductionReport $record): void {
                app(ProductionReportWorkflowService::class)->submit($record);

                Notification::make()
                    ->title('Production report submitted')
                    ->body('Completed job statuses have been synced.')
                    ->success()
                    ->send();
            });
    }

    public static function carryOver(): Action
    {
        return Action::make('carry_over')
            ->label("Carry Over to Next Week's Plan")
            ->icon('heroicon-o-arrow-uturn-right')
            ->color('warning')
            ->requiresConfirmation()
            ->visible(fn (ProductionReport $record): bool => app(ProductionReportWorkflowService::class)->summary($record)['carry_over_items'] !== [])
            ->action(function (ProductionReport $record) {
                try {
                    $nextPlan = app(ProductionReportWorkflowService::class)->carryOverToNextWeek($record);

                    Notification::make()
                        ->title('Unfinished items carried over')
                        ->body('Added to weekly plan '.$nextPlan->week_start->format('M d').' - '.$nextPlan->week_end->format('M d').'.')
                        ->success()
                        ->send();

                    return redirect(ProductionPlanResource::getUrl('edit', ['record' => $nextPlan]));
                } catch (ValidationException $exception) {
                    Notification::make()
                        ->title('Nothing to carry over')
                        ->body(collect($exception->errors())->flatten()->implode(' '))
                        ->warning()
                        ->send();

                    return null;
                }
            });
    }

    public static function edit(): EditAction
    {
        return EditAction::make()
            ->color('gray')
            ->visible(fn (ProductionReport $record): bool => $record->status === 'draft');
    }

    public static function delete(): DeleteAction
    {
        return DeleteAction::make()
            ->visible(fn (ProductionReport $record): bool => $record->status === 'draft');
    }
}
