<?php

namespace App\Filament\Resources\Proformas\Actions;

use App\Filament\Resources\JobOrders\JobOrderResource;
use App\Models\Proforma;
use App\Services\Proformas\ProformaPdfService;
use App\Services\Proformas\ProformaWorkflowService;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;

class ProformaActions
{
    public static function make(bool $includeDelete = false): ActionGroup
    {
        return ActionGroup::make(array_filter([
            self::download(),
            self::email(),
            self::approve(),
            self::createJobOrder(),
            Action::make('view_job_orders')->label('Job Orders')->icon('heroicon-o-briefcase')
                ->visible(fn (Proforma $record): bool => $record->jobOrders()->exists())
                ->url(fn (Proforma $record): string => JobOrderResource::getUrl('index', ['filters' => ['proforma_id' => ['value' => $record->id]]])),
            self::edit(),
            $includeDelete ? self::delete() : null,
        ]));
    }

    public static function download(): Action
    {
        return Action::make('download')
            ->label('Download')
            ->icon('heroicon-o-arrow-down-tray')
            ->color('gray')
            ->url(fn (Proforma $record): ?string => app(ProformaPdfService::class)->downloadUrl($record))
            ->openUrlInNewTab();
    }

    public static function email(): Action
    {
        return Action::make('email')
            ->label('Email')
            ->icon('heroicon-o-envelope')
            ->color('gray')
            ->schema([
                TextInput::make('email')
                    ->email()
                    ->required()
                    ->default(fn (Proforma $record): ?string => $record->email_recipient ?? $record->partner?->email),
                Textarea::make('message')->rows(3),
            ])
            ->action(function (array $data, Proforma $record): void {
                try {
                    app(ProformaPdfService::class)->email($record, $data['email'], $data['message'] ?? null);
                    Notification::make()->title('Proforma emailed')->success()->send();
                } catch (\Throwable $e) {
                    Notification::make()
                        ->title('Email failed')
                        ->body($e->getMessage())
                        ->danger()
                        ->send();
                }
            });
    }

    public static function approve(): Action
    {
        return Action::make('approve')
            ->label('Approve')
            ->icon('heroicon-o-check-circle')
            ->color('gray')
            ->requiresConfirmation()
            ->visible(fn (Proforma $record): bool => in_array($record->status, ['draft', 'sent'], true))
            ->action(function (Proforma $record): void {
                $record->update([
                    'status' => 'approved',
                    'approved_at' => now(),
                    'approved_by' => auth()->id(),
                ]);

                Notification::make()->title('Proforma approved')->success()->send();
            });
    }

    public static function createJobOrder(): Action
    {
        return Action::make('create_job_order')
            ->label('Create Job Orders')
            ->icon('heroicon-o-briefcase')
            ->color('gray')
            ->visible(fn (Proforma $record): bool => $record->canCreateJobOrder())
            ->authorize(fn (): bool => JobOrderResource::canCreate())
            ->schema(fn (Proforma $record): array => $record->costEstimate?->deadline ? [] : [
                DatePicker::make('production_due_date')->label('Production due')->required(),
            ])
            ->action(function (Proforma $record, array $data) {
                $jobOrders = app(ProformaWorkflowService::class)->createJobOrders($record, $data['production_due_date'] ?? null);

                Notification::make()
                    ->title('Job order created')
                    ->body($jobOrders->count().' job orders were created from '.$record->proforma_number.'.')
                    ->success()
                    ->send();

                if ($jobOrders->count() === 1) {
                    return redirect(JobOrderResource::getUrl('view', ['record' => $jobOrders->first()]));
                }

                return redirect(JobOrderResource::getUrl('index', ['filters' => ['proforma_id' => ['value' => $record->id]]]));
            });
    }

    public static function edit(): EditAction
    {
        return EditAction::make()
            ->color('gray')
            ->visible(fn (Proforma $record): bool => $record->status === 'draft');
    }

    public static function delete(): DeleteAction
    {
        return DeleteAction::make()
            ->visible(fn (Proforma $record): bool => $record->status === 'draft');
    }
}
