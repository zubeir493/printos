<?php

namespace App\Filament\Resources\Proformas\Actions;

use App\Filament\Resources\SalesOrders\SalesOrderResource;
use App\Models\Proforma;
use App\Models\SalesOrder;
use App\Services\Proformas\ProformaPdfService;
use App\Services\Proformas\ProformaWorkflowService;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Illuminate\Support\Facades\Gate;

class ProformaActions
{
    public static function make(bool $includeDelete = false): ActionGroup
    {
        return ActionGroup::make(array_filter([
            self::download(),
            self::email(),
            self::approve(),
            self::createJobOrder(),
            Action::make('view_order')->label('View Order')->visible(fn (Proforma $record): bool => $record->salesOrder()->exists() && SalesOrderResource::canViewAny())
                ->url(fn (Proforma $record): ?string => $record->salesOrder ? SalesOrderResource::getUrl('view', ['record' => $record->salesOrder]) : null),
            Action::make('reject')->label('Reject')->requiresConfirmation()->visible(fn (Proforma $record): bool => auth()->user()?->can('create', Proforma::class) && in_array($record->status, ['draft', 'sent'], true))
                ->action(function (Proforma $record): void {
                    Gate::authorize('create', Proforma::class);
                    $record->newQuery()->whereKey($record->id)->whereIn('status', ['draft', 'sent'])->update(['status' => 'rejected']);
                }),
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
        return Action::make('approve')->label('Mark as sent')->color('gray')
            ->visible(fn (Proforma $record): bool => auth()->user()?->can('create', Proforma::class) && $record->status === 'draft' && ! $record->expiry_date?->isBefore(today()))
            ->action(function (Proforma $record): void {
                Gate::authorize('create', Proforma::class);
                Proforma::whereKey($record->id)->where('status', 'draft')->update(['status' => 'sent']);
            });
    }

    public static function createJobOrder(): Action
    {
        return Action::make('create_job_order')
            ->label('Approve & Convert to Order')
            ->icon('heroicon-o-briefcase')
            ->color('gray')
            ->visible(fn (Proforma $record): bool => SalesOrderResource::canCreate() && $record->canCreateJobOrder())
            ->action(function (Proforma $record) {
                Gate::authorize('create', SalesOrder::class);
                $order = app(ProformaWorkflowService::class)->convert($record);

                return redirect(SalesOrderResource::getUrl('view', ['record' => $order]));
            });
    }

    public static function edit(): EditAction
    {
        return EditAction::make()
            ->color('gray')
            ->visible(fn (Proforma $record): bool => $record->status === 'draft' && ! $record->isEstimateBundle());
    }

    public static function delete(): DeleteAction
    {
        return DeleteAction::make()
            ->visible(fn (Proforma $record): bool => $record->status === 'draft' && ! $record->isEstimateBundle());
    }
}
