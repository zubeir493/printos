<?php

namespace App\Filament\Resources\JobOrders\Actions;

use App\Filament\Resources\CostEstimates\CostEstimateResource;
use App\Filament\Resources\JobOrders\JobOrderResource;
use App\Filament\Resources\SalesOrders\SalesOrderResource;
use App\Filament\Support\MaterialRequestActionForms;
use App\Filament\Support\PanelAccess;
use App\Models\CostEstimate;
use App\Models\InventoryItem;
use App\Models\JobOrder;
use App\Models\SalesOrder;
use App\Services\JobOrders\JobOrderWorkflow;
use App\Services\JobOrders\ReorderService;
use App\Services\MaterialIssueService;
use App\Services\ReturnJobMaterials;
use App\Support\Money;
use App\Support\Permissions;
use App\Support\WarehouseAccess;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Actions\DeleteAction;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Radio;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Utilities\Get;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

class JobOrderActions
{
    public static function make(bool $includeDelete = true): ActionGroup
    {
        return ActionGroup::make(array_filter([
            self::edit(), self::reorder(),
            self::print(),
            self::activate(),
            JobOrderWorkflowActions::assignDesigner(),
            JobOrderWorkflowActions::assignTypist(),
            JobOrderWorkflowActions::sendToProduction(),
            JobOrderWorkflowActions::requestMaterials(),
            JobOrderWorkflowActions::logProduction(),
            self::complete(),
            self::cancel(),
            self::issueMaterials(),
            self::returnMaterials(),
            $includeDelete ? self::delete() : null,
        ]));
    }

    public static function edit(): Action
    {
        return Action::make('edit')
            ->label('Edit')
            ->icon('heroicon-o-pencil-square')
            ->color('gray')
            ->url(fn ($record): string => JobOrderResource::getUrl('edit', ['record' => $record]))
            ->visible(fn ($record = null): bool => is_object($record)
                && Permissions::allows('job-orders', 'update', PanelAccess::legacyRoleIs('admin', 'operations'))
                && Gate::allows('update', $record));
    }

    public static function reorder(): Action
    {
        $canRequote = fn (): bool => Gate::allows('create', CostEstimate::class);
        $canRepeatDirect = fn (): bool => Gate::allows('create', SalesOrder::class) && Gate::allows('create', JobOrder::class);

        return Action::make('reorder')
            ->authorize(fn (JobOrder $record): bool => filled($record->partner_id)
                && Permissions::allows('job-orders', 'reorder', PanelAccess::legacyRoleIs('admin', 'operations'))
                && ($canRequote() || $canRepeatDirect()))
            ->label('Reorder')
            ->icon('heroicon-o-arrow-path')
            ->color('gray')
            ->visible(fn ($record = null): bool => $record instanceof JobOrder
                && filled($record->partner_id)
                && Permissions::allows('job-orders', 'reorder', PanelAccess::legacyRoleIs('admin', 'operations'))
                && ($canRequote() || $canRepeatDirect())
                && in_array((string) $record->status, ['completed', 'cancelled'], true))
            ->modalHeading(fn (JobOrder $record): string => 'Reorder '.$record->job_order_number)
            ->modalDescription('Re-quote with live material and machine prices, or place a direct repeat order.')
            ->modalSubmitActionLabel('Create Reorder')
            ->schema(fn (JobOrder $record): array => [
                Radio::make('mode')
                    ->label('Reorder mode')
                    ->options(array_filter([
                        'requote' => $canRequote() ? 'Re-Quote (Edit Qty / Update Prices)' : null,
                        'direct' => $canRepeatDirect() ? 'Direct Repeat Order' : null,
                    ]))
                    ->default($canRequote() ? 'requote' : 'direct')
                    ->live()
                    ->required(),
                TextInput::make('quantity')
                    ->label('Quantity')
                    ->integer()
                    ->minValue(1)
                    ->default((int) $record->quantity)
                    ->required(),
                Toggle::make('reuse_tooling')
                    ->label('Reuse existing plates / dies (zero tooling setup cost)')
                    ->default(app(ReorderService::class)->hasReusableTooling($record)),
                Radio::make('pricing_mode')
                    ->label('Pricing')
                    ->options(array_filter([
                        'recalculated' => filled($record->cost_estimate_id) ? 'Recalculated (live material & machine prices)' : null,
                        'last_agreed' => 'Last agreed price',
                    ]))
                    ->descriptions(array_filter([
                        'last_agreed' => PanelAccess::canSeeMoneyValues() && filled($record->salesOrderItem?->unit_price ?? $record->costEstimate?->unit_price)
                            ? 'Last unit price: '.Money::format((float) ($record->salesOrderItem?->unit_price ?? $record->costEstimate?->unit_price), 4)
                            : null,
                    ]))
                    ->default(filled($record->cost_estimate_id) ? 'recalculated' : 'last_agreed')
                    ->visible(fn (Get $get): bool => $get('mode') === 'direct')
                    ->required(fn (Get $get): bool => $get('mode') === 'direct'),
                Toggle::make('artwork_unchanged')
                    ->label('Artwork unchanged (mark proof approved)')
                    ->default(true)
                    ->visible(fn (Get $get): bool => $get('mode') === 'direct'),
                DatePicker::make('promised_delivery_date')
                    ->label('Promised delivery date')
                    ->default(today()->addWeek())
                    ->visible(fn (Get $get): bool => $get('mode') === 'direct')
                    ->required(fn (Get $get): bool => $get('mode') === 'direct'),
            ])
            ->action(function (JobOrder $record, array $data) {
                $service = app(ReorderService::class);

                try {
                    if (($data['mode'] ?? 'requote') === 'direct') {
                        Gate::authorize('create', SalesOrder::class);
                        Gate::authorize('create', JobOrder::class);

                        $order = $service->createDirectRepeatOrder($record, [
                            'pricing_mode' => $data['pricing_mode'] ?? 'last_agreed',
                            'quantity' => (int) ($data['quantity'] ?? $record->quantity),
                            'reuse_tooling' => (bool) ($data['reuse_tooling'] ?? false),
                            'artwork_unchanged' => (bool) ($data['artwork_unchanged'] ?? true),
                            'promised_delivery_date' => $data['promised_delivery_date'] ?? today()->addWeek(),
                        ]);

                        Notification::make()
                            ->title('Repeat order created')
                            ->body("Created {$order->order_number} from {$record->job_order_number}.")
                            ->success()
                            ->send();

                        return redirect(SalesOrderResource::getUrl('view', ['record' => $order]));
                    }

                    Gate::authorize('create', CostEstimate::class);

                    $estimate = $service->createRequoteEstimate($record, [
                        'quantity' => (int) ($data['quantity'] ?? $record->quantity),
                        'reuse_tooling' => (bool) ($data['reuse_tooling'] ?? false),
                    ]);

                    Notification::make()
                        ->title('Re-quote estimate created')
                        ->body("Created {$estimate->estimate_number} with live material and machine prices.")
                        ->success()
                        ->send();

                    return redirect(CostEstimateResource::getUrl('edit', ['record' => $estimate]));
                } catch (ValidationException $exception) {
                    Notification::make()
                        ->title('Reorder could not be created')
                        ->body(collect($exception->errors())->flatten()->implode(' '))
                        ->danger()
                        ->persistent()
                        ->send();

                    return null;
                }
            });
    }

    public static function print(): Action
    {
        return Action::make('print_job_order')
            ->label('Print Job Ticket')
            ->icon('heroicon-o-printer')
            ->color('gray')
            ->visible(fn (?JobOrder $record): bool => $record && (string) $record->status !== 'draft' && Gate::allows('printTicket', $record))
            ->url(fn ($record): string => route('job-orders.print', $record))
            ->openUrlInNewTab();
    }

    public static function activate(): Action
    {
        return Action::make('activate')
            ->label('Start Job Order')->authorize(fn ($record): bool => Gate::allows('runWorkflowAction', [$record, 'activate']))
            ->icon('heroicon-o-rocket-launch')
            ->color('gray')
            ->visible(fn ($record = null): bool => is_object($record)
                && (string) $record->status === 'draft')
            ->requiresConfirmation()
            ->modalHeading('Start this Job Order?')
            ->modalDescription('Start the design and preparation stage for this job.')
            ->action(function ($record): void {
                try {
                    app(JobOrderWorkflow::class)->transition($record, 'design');

                    Notification::make()
                        ->title('Job order started')
                        ->success()
                        ->send();
                } catch (ValidationException $exception) {
                    Notification::make()
                        ->title('Job order cannot be started')
                        ->body(collect($exception->errors())->flatten()->implode(' '))
                        ->danger()
                        ->persistent()
                        ->send();
                } catch (\Throwable $exception) {
                    Notification::make()
                        ->title('Job order could not be started')
                        ->body($exception->getMessage())
                        ->danger()
                        ->persistent()
                        ->send();
                }
            });
    }

    public static function complete(): Action
    {
        return Action::make('complete')
            ->label('Mark as Completed')->authorize(fn ($record): bool => Gate::allows('runWorkflowAction', [$record, 'complete']))
            ->icon('heroicon-o-check-circle')
            ->color('gray')
            ->visible(fn ($record = null): bool => is_object($record)
                && in_array((string) $record->status, ['production', 'ready_for_dispatch'], true)
                && $record->canComplete())
            ->requiresConfirmation()
            ->modalHeading('Complete Job Order')
            ->modalDescription('Sign off the finished quantity after production.')
            ->action(function ($record): void {
                app(JobOrderWorkflow::class)->transition($record, 'completed');
                Notification::make()->title('Job order marked as completed')->success()->send();
            });
    }

    public static function cancel(): Action
    {
        return Action::make('cancel_job_order')
            ->label('Cancel')->authorize(fn ($record): bool => Gate::allows('runWorkflowAction', [$record, 'cancel_job_order']))
            ->icon('heroicon-o-x-circle')
            ->color('gray')
            ->visible(fn ($record = null): bool => is_object($record)
                && in_array((string) $record->status, ['design', 'production', 'ready_for_dispatch'], true))
            ->form([
                Textarea::make('cancel_reason')
                    ->label('Reason for cancellation')
                    ->placeholder('Why is this job order being cancelled?')
                    ->required()
                    ->rows(3),
            ])
            ->modalHeading('Cancel Job Order')
            ->action(function (JobOrder $record, array $data): void {
                try {
                    DB::transaction(function () use ($record, $data): void {
                        $record->cancel();
                        $record->update(['remarks' => trim(($record->remarks ? $record->remarks."\n\n" : '').'Cancelled: '.$data['cancel_reason'])]);
                    });
                } catch (ValidationException $exception) {
                    Notification::make()->title('Job cannot be cancelled')->body(collect($exception->errors())->flatten()->implode(' '))
                        ->danger()->persistent()->send();

                    return;
                }
                Notification::make()->title('Job order cancelled')->danger()->send();
            });
    }

    public static function issueMaterials(): Action
    {
        return Action::make('issue_materials')->authorize(fn ($record): bool => Gate::allows('manageMaterials', [$record, 'issue_materials']))
            ->label('Issue Materials')
            ->icon('heroicon-o-archive-box-arrow-down')
            ->color('gray')
            ->visible(
                fn ($record = null): bool => is_object($record) &&
                    Gate::allows('manageMaterials', [$record, 'issue_materials']) &&
                    in_array((string) $record->status, ['design', 'production'], true) &&
                    ! $record->production_completed_at &&
                    $record->materialRequests()
                        ->whereColumn('issued_quantity', '<', 'requested_quantity')
                        ->whereDoesntHave('pendingIssueApprovals', fn ($query) => $query->where('status', 'pending'))
                        ->exists()
            )
            ->modalWidth('lg')
            ->form(fn ($record): array => [
                MaterialRequestActionForms::warehouseSelect(),
                MaterialRequestActionForms::issueItemsRepeater(
                    fn ($query) => $query,
                ),
            ])
            ->action(function ($record, array $data): void {
                try {
                    $results = ['issued' => 0, 'pending_approval' => 0];

                    foreach ($data['items'] as $item) {
                        if ($item['quantity'] <= 0) {
                            continue;
                        }

                        $materialRequest = $record->materialRequests()->findOrFail($item['material_request_id']);
                        $result = app(MaterialIssueService::class)->issue($materialRequest, (int) $data['warehouse_id'], (float) $item['quantity'], auth()->user());
                        $results[$result['status']]++;
                    }

                    Notification::make()
                        ->title(trim(collect([
                            $results['issued'] ? "{$results['issued']} item(s) issued" : null,
                            $results['pending_approval'] ? "{$results['pending_approval']} item(s) sent for approval" : null,
                        ])->filter()->implode(' | ')) ?: 'No materials processed')
                        ->success()
                        ->send();
                } catch (\Exception $e) {
                    Notification::make()
                        ->title('Error Issuing Materials')
                        ->body($e->getMessage())
                        ->danger()
                        ->persistent()
                        ->send();
                }
            });
    }

    public static function returnMaterials(): Action
    {
        return Action::make('return_materials')
            ->authorize(fn ($record): bool => Gate::allows('returnMaterials', [$record, 'return_materials']))
            ->label('Return Materials')->icon('heroicon-o-arrow-path')->color('gray')
            ->visible(fn ($record): bool => Gate::allows('returnMaterials', [$record, 'return_materials'])
                && $record->materialRequests()->where('issued_quantity', '>', 0)->exists())
            ->schema([
                Repeater::make('items')->addable(false)->deletable(false)->reorderable(false)
                    ->schema([
                        Hidden::make('material_request_id'),
                        Hidden::make('returnable_quantity'),
                        Select::make('inventory_item_id')->label('Material')
                            ->options(fn () => InventoryItem::pluck('name', 'id'))->disabled()->dehydrated(),
                        Select::make('warehouse_id')->label('Source Warehouse')
                            ->options(fn () => WarehouseAccess::warehouses()->pluck('name', 'id'))->disabled()->dehydrated()->required(),
                        TextInput::make('quantity')->label('Quantity to Return')->numeric()->minValue(0)->required()
                            ->hint(fn (callable $get): string => 'Available to return: '.($get('returnable_quantity') ?? 0)),
                    ])->columns(3)
                    ->default(fn ($record): array => app(ReturnJobMaterials::class)->rowsFor($record)),
            ])
            ->action(function ($record, array $data): void {
                app(ReturnJobMaterials::class)->handle($record, $data['items']);
                Notification::make()->title('Materials Returned Successfully')->success()->send();
            });
    }

    public static function delete(): DeleteAction
    {
        return DeleteAction::make()
            ->visible(fn (?JobOrder $record): bool => $record !== null && (string) $record->status === 'draft');
    }
}
