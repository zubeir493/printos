<?php

namespace App\Filament\Resources\CostEstimates\Actions;

use App\Filament\Resources\SalesOrders\SalesOrderResource;
use App\Models\CostEstimate;
use App\Models\Partner;
use App\Models\Proforma;
use App\Models\SalesOrder;
use App\Services\Costing\CostEstimateService;
use App\Services\Proformas\ProformaWorkflowService;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Select;
use Filament\Notifications\Notification;
use Illuminate\Support\Facades\Gate;
use Livewire\Component;

class CostEstimateActions
{
    public static function make(bool $includeDelete = false): ActionGroup
    {
        return ActionGroup::make(array_filter([
            self::edit(),
            self::finalize(),
            self::createProforma(),
            Action::make('confirmOrder')
                ->label('Confirm & Create Order')
                ->icon('heroicon-o-shopping-cart')
                ->color('gray')
                ->visible(fn (CostEstimate $record): bool => in_array($record->status, ['draft', 'finalized'], true) && SalesOrderResource::canCreate())
                ->action(function (CostEstimate $record) {
                    Gate::authorize('create', SalesOrder::class);
                    $order = app(ProformaWorkflowService::class)->confirm($record);

                    return redirect(SalesOrderResource::getUrl('view', ['record' => $order]));
                }),
            $includeDelete ? self::delete() : null,
        ]));
    }

    public static function edit(): EditAction
    {
        return EditAction::make()
            ->color('gray')
            ->visible(fn (CostEstimate $record): bool => $record->isEditable());
    }

    public static function finalize(): Action
    {
        return Action::make('finalize')
            ->label('Finalize')
            ->icon('heroicon-o-check-circle')
            ->color('gray')
            ->requiresConfirmation()
            ->visible(fn (CostEstimate $record): bool => $record->status === 'draft')
            ->action(function (CostEstimate $record, Component $livewire): void {
                app(CostEstimateService::class)->finalize($record);
                $record->refresh();
                unset($livewire->estimatorResult, $livewire->estimatorComparisons);
                Notification::make()->title('Estimate finalized')->success()->send();
            });
    }

    public static function createProforma(): Action
    {
        return Action::make('create_proforma')
            ->label('Create Proforma')
            ->icon('heroicon-o-document-text')
            ->color('gray')
            ->visible(fn (CostEstimate $record): bool => auth()->user()?->can('create', Proforma::class) && in_array($record->status, ['draft', 'finalized'], true))
            ->schema([
                Select::make('partner_id')
                    ->label('Customer')
                    ->getSearchResultsUsing(fn (string $search): array => Partner::query()
                        ->where('is_customer', true)
                        ->where('name', 'like', "%{$search}%")
                        ->orderBy('name')
                        ->limit(50)
                        ->pluck('name', 'id')
                        ->all())
                    ->getOptionLabelUsing(fn ($value): ?string => Partner::query()->where('is_customer', true)->whereKey($value)->value('name'))
                    ->exists('partners', 'id', modifyRuleUsing: fn ($rule) => $rule->where('is_customer', true))
                    ->searchable()
                    ->required(),
                DatePicker::make('issue_date')
                    ->default(now())
                    ->required(),
                DatePicker::make('expiry_date')
                    ->default(now()->addDays(15))
                    ->afterOrEqual('issue_date')
                    ->required(),
            ])
            ->action(function (array $data, CostEstimate $record, Component $livewire): void {
                Gate::authorize('create', Proforma::class);
                $proforma = app(CostEstimateService::class)->createProforma($record, $data);
                $record->refresh();
                unset($livewire->estimatorResult, $livewire->estimatorComparisons);

                Notification::make()
                    ->title('Proforma created')
                    ->body($proforma->proforma_number)
                    ->success()
                    ->send();
            });
    }

    public static function delete(): DeleteAction
    {
        return DeleteAction::make()
            ->visible(fn (CostEstimate $record): bool => $record->status === 'draft');
    }
}
