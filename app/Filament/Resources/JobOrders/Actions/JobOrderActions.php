<?php

namespace App\Filament\Resources\JobOrders\Actions;

use App\Enums\PaymentTransactionType;
use App\Filament\Resources\JobOrders\JobOrderResource;
use App\Filament\Resources\PurchaseOrders\Pages\EditPurchaseOrder;
use App\Filament\Support\MaterialRequestActionForms;
use App\Filament\Support\PanelAccess;
use App\Models\Bank;
use App\Models\InventoryBalance;
use App\Models\InventoryItem;
use App\Models\JobOrder;
use App\Models\Partner;
use App\Models\Payment;
use App\Models\PurchaseOrder;
use App\Models\Warehouse;
use App\Services\InvoiceGeneratorService;
use App\Services\JobOrders\DuplicateJobOrder;
use App\Services\JobOrders\JobOrderWorkflow;
use App\Services\MaterialIssueService;
use App\Services\ReturnJobMaterials;
use App\Support\Money;
use App\Support\PaymentMethod;
use App\Support\Permissions;
use App\Support\WarehouseAccess;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Actions\DeleteAction;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Grid;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

class JobOrderActions
{
    public static function make(bool $includeDelete = true): ActionGroup
    {
        return ActionGroup::make(array_filter([
            self::edit(),
            self::reorder(),
            self::print(),
            self::activate(),
            JobOrderWorkflowActions::assignDesigner(),
            JobOrderWorkflowActions::assignTypist(),
            JobOrderWorkflowActions::sendToProduction(),
            JobOrderWorkflowActions::requestMaterials(),
            JobOrderWorkflowActions::logProduction(),
            JobOrderCostActions::worksheet(),
            JobOrderCostActions::linkEstimate(),
            JobOrderCostActions::approveEstimate(),
            JobOrderCostActions::worksheet(actual: true),
            JobOrderCostActions::receive(),
            JobOrderCostActions::productTax(),
            self::complete(),
            self::cancel(),
            self::issueMaterials(),
            self::returnMaterials(),
            self::generatePurchaseOrder(),
            self::invoice(),
            self::pay(),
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
        return Action::make('reorder')->authorize(fn ($record): bool => Gate::allows('create', JobOrder::class))
            ->label('Reorder')
            ->icon('heroicon-o-document-duplicate')
            ->color('gray')
            ->visible(fn ($record = null): bool => is_object($record)
                && Permissions::allows('job-orders', 'reorder', PanelAccess::legacyRoleIs('admin', 'operations'))
                && in_array((string) $record->status, ['completed', 'cancelled'], true))
            ->requiresConfirmation()
            ->modalHeading('Reorder this job order?')
            ->modalDescription('This creates a new draft job order with the same specifications and current dates.')
            ->action(function ($record) {
                $duplicate = app(DuplicateJobOrder::class)->handle($record);

                Notification::make()
                    ->title('Job order duplicated')
                    ->body("Created {$duplicate->job_order_number}.")
                    ->success()
                    ->send();

                return redirect(JobOrderResource::getUrl('edit', ['record' => $duplicate]));
            });
    }

    public static function print(): Action
    {
        return Action::make('print_job_order')
            ->label('Print Job Order')
            ->icon('heroicon-o-printer')
            ->color('gray')
            ->visible(fn (?JobOrder $record): bool => $record !== null && (string) $record->status !== 'draft')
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
                && (string) $record->status === 'production'
                && $record->canComplete())
            ->requiresConfirmation()
            ->modalHeading('Complete Job Order')
            ->modalDescription('Complete this job after production and its payment requirements are satisfied.')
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
                && in_array((string) $record->status, ['design', 'production'], true))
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

    public static function invoice(): Action
    {
        return Action::make('invoice')->authorize(fn ($record): bool => Gate::allows('recordPayment', [$record, 'invoice']))
            ->label('Invoice')
            ->icon('heroicon-o-document-text')
            ->color('gray')
            ->hidden(fn ($record = null): bool => ! is_object($record)
                || ! in_array((string) $record->status, ['design', 'production', 'completed'], true)
                || $record->invoices()->exists()
                || ! Permissions::allows('job-orders', 'invoice', PanelAccess::canSeeMoneyValues())
                || $record->balance <= 0
                || ($record->production_mode ?? null) === 'make_to_stock')
            ->action(function ($record): void {
                try {
                    $invoiceService = app(InvoiceGeneratorService::class);
                    $result = $invoiceService->generateFromJobOrder($record);

                    Notification::make()
                        ->title('Invoice Generated')
                        ->body('Invoice '.$result['invoice_data']['invoice_number'].' created successfully.')
                        ->success()
                        ->actions([
                            Action::make('download')
                                ->label('Download')
                                ->color('gray')
                                ->url($invoiceService->getInvoicePath($result['filename']))
                                ->openUrlInNewTab(),
                        ])
                        ->send();
                } catch (\Exception $e) {
                    Notification::make()
                        ->title('Invoice Action Failed')
                        ->body($e->getMessage())
                        ->danger()
                        ->send();
                }
            });
    }

    public static function pay(): Action
    {
        return Action::make('pay')->authorize(fn ($record): bool => Gate::allows('recordPayment', [$record, 'pay']))
            ->label('Receive Payment')
            ->icon('heroicon-o-banknotes')
            ->color('gray')
            ->visible(fn ($record = null): bool => is_object($record)
                && $record->balance > 0
                && Permissions::allows('job-orders', 'pay', PanelAccess::canAccessFinanceSection())
                && in_array((string) $record->status, ['design', 'production', 'completed'], true)
                && ($record->production_mode ?? null) !== 'make_to_stock')
            ->schema([
                Grid::make(2)->schema([
                    Select::make('method')
                        ->label('Payment method')
                        ->options([
                            'cash' => 'Cash',
                            'bank' => 'Bank Transfer',
                            'cheque' => 'Cheque',
                        ])
                        ->default('bank')
                        ->required()
                        ->live(),
                    Select::make('bank_id')
                        ->label('Bank Account')
                        ->options(fn (): array => Bank::query()->orderBy('name')->pluck('name', 'id')->all())
                        ->searchable()
                        ->preload()
                        ->visible(fn (callable $get): bool => PaymentMethod::requiresBank($get('method')))
                        ->required(fn (callable $get): bool => PaymentMethod::requiresBank($get('method'))),
                    DatePicker::make('payment_date')
                        ->label('Payment Date')
                        ->default(now())
                        ->required(),
                    TextInput::make('amount')
                        ->label('Total Applied')
                        ->required()
                        ->numeric()
                        ->suffix(fn (): string => Money::suffix())
                        ->default(fn ($record) => $record->balance)
                        ->helperText(fn ($record) => 'Balance: '.Money::format($record->balance)),
                    TextInput::make('withholding_amount')
                        ->label('Withholding')
                        ->numeric()
                        ->default(0)
                        ->minValue(0)
                        ->maxValue(fn (callable $get): float => (float) ($get('amount') ?? 0))
                        ->suffix(fn (): string => Money::suffix()),
                    TextInput::make('reference')
                        ->label('Memo / Reference')
                        ->placeholder('Receipt number, cheque number, or short note')
                        ->maxLength(255),
                ]),
            ])
            ->action(function ($record, array $data) {
                try {
                    DB::transaction(function () use ($record, $data): void {
                        $lockedRecord = $record->newQuery()
                            ->lockForUpdate()
                            ->findOrFail($record->getKey());
                        $amount = (float) $data['amount'];
                        $withholdingAmount = (float) ($data['withholding_amount'] ?? 0);

                        if ($amount > $lockedRecord->balance) {
                            throw new \Exception('Cannot pay more than the remaining balance of '.Money::format($lockedRecord->balance).'.');
                        }

                        if ($withholdingAmount > $amount) {
                            throw new \Exception('Withholding cannot be greater than the settled payment amount.');
                        }

                        Payment::create([
                            'partner_id' => $lockedRecord->partner_id,
                            'payment_date' => $data['payment_date'],
                            'transaction_type' => PaymentTransactionType::CUSTOMER_RECEIPT->value,
                            'amount' => $amount,
                            'withholding_amount' => $withholdingAmount,
                            'method' => $data['method'],
                            'bank_id' => $data['bank_id'] ?? null,
                            'reference' => $data['reference'] ?? 'Payment for '.$lockedRecord->job_order_number,
                            'payable_type' => get_class($lockedRecord),
                            'payable_id' => $lockedRecord->id,
                        ]);

                        $lockedRecord->updateQuietly([
                            'advance_paid' => true,
                            'advance_amount' => $lockedRecord->paid_amount,
                        ]);
                        $lockedRecord->refresh()->syncCompletionStatus();
                    });

                    Notification::make()
                        ->title('Payment Recorded')
                        ->body(Money::format($data['amount'])." applied to {$record->job_order_number}.")
                        ->success()
                        ->send();
                } catch (\Exception $e) {
                    Notification::make()
                        ->title('Payment Failed')
                        ->body($e->getMessage())
                        ->danger()
                        ->send();
                }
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

    public static function generatePurchaseOrder(): Action
    {
        $canGenerate = fn (): bool => Permissions::allows('purchase-orders', 'create', PanelAccess::legacyRoleIs('admin', 'operations'))
            && Permissions::allows('job-orders', 'generate_po', PanelAccess::legacyRoleIs('admin', 'operations'));

        return Action::make('generate_po')->authorize(fn ($record): bool => $canGenerate())
            ->label('Generate PO')
            ->icon('heroicon-o-shopping-cart')
            ->color('gray')
            ->visible(
                fn ($record = null): bool => is_object($record) &&
                    $canGenerate() &&
                    in_array((string) $record->status, ['design', 'production'], true) &&
                    ! $record->production_completed_at &&
                    collect($record->materials_summary)->where('shortage', '>', 0)->isNotEmpty()
            )
            ->form([
                Select::make('partner_id')
                    ->label('Supplier')
                    ->getSearchResultsUsing(fn (string $search): array => Partner::query()
                        ->where('is_supplier', true)
                        ->where('name', 'like', "%{$search}%")
                        ->orderBy('name')
                        ->limit(50)
                        ->pluck('name', 'id')
                        ->all())
                    ->getOptionLabelUsing(fn ($value): ?string => Partner::query()->where('is_supplier', true)->whereKey($value)->value('name'))
                    ->exists('partners', 'id', modifyRuleUsing: fn ($rule) => $rule->where('is_supplier', true))
                    ->required()
                    ->searchable(),
                Select::make('warehouse_id')
                    ->label('Supply warehouse')
                    ->placeholder('All authorized warehouses')
                    ->options(fn (): array => WarehouseAccess::warehouses()->orderBy('name')->pluck('name', 'id')->all())
                    ->searchable(),
            ])
            ->requiresConfirmation()
            ->action(function ($record, array $data) use ($canGenerate) {
                try {
                    $purchaseOrder = DB::transaction(function () use ($record, $data, $canGenerate): PurchaseOrder {
                        abort_unless($canGenerate(), 403);

                        $lockedJob = JobOrder::query()->lockForUpdate()->findOrFail($record->getKey());

                        if (! in_array((string) $lockedJob->status, ['design', 'production'], true) || $lockedJob->production_completed_at) {
                            throw new \Exception('Purchase orders can only be generated for active jobs.');
                        }

                        $warehouseId = filled($data['warehouse_id'] ?? null) ? (int) $data['warehouse_id'] : null;

                        if ($warehouseId !== null) {
                            WarehouseAccess::authorize($warehouseId);
                            Warehouse::query()->findOrFail($warehouseId);
                        }

                        $materialIds = collect($lockedJob->paper ?? [])
                            ->pluck('inventory_item_id')
                            ->filter()
                            ->unique()
                            ->values()
                            ->all();

                        if ($materialIds !== []) {
                            $balanceQuery = InventoryBalance::query()->whereIn('inventory_item_id', $materialIds);
                            if ($warehouseId !== null) {
                                $balanceQuery->where('warehouse_id', $warehouseId);
                            } else {
                                $balanceQuery->whereIn('warehouse_id', WarehouseAccess::warehouses()->select('warehouses.id'));
                            }
                            $balanceQuery->lockForUpdate()->get();
                        }

                        $missingMaterials = collect($lockedJob->materialsSummaryFor($warehouseId))
                            ->where('shortage', '>', 0)
                            ->values();

                        if ($missingMaterials->isEmpty()) {
                            throw new \Exception('No material shortages remain for the selected supply warehouse.');
                        }

                        $lines = [];
                        foreach ($missingMaterials as $material) {
                            $inventoryItem = InventoryItem::find($material['inventory_item_id']);

                            if (! $inventoryItem) {
                                continue;
                            }

                            $shortage = (float) $material['shortage'];
                            $purchaseQty = round((float) ($material['shortage_purchase_qty'] ?? $inventoryItem->toPurchaseUnits($shortage)), 4);

                            if ($purchaseQty <= 0) {
                                continue;
                            }

                            $unitPrice = (float) ($material['price_per_purchase_unit'] ?? $inventoryItem->pricePerPurchaseUnit());

                            $lines[] = [
                                'inventory_item_id' => $inventoryItem->id,
                                'quantity' => $purchaseQty,
                                'unit_price' => $unitPrice,
                                'total' => round($purchaseQty * $unitPrice, 2),
                                'status' => 'pending',
                            ];
                        }

                        if ($lines === []) {
                            throw new \Exception('No material shortages remain for the selected supply warehouse.');
                        }

                        $purchaseOrder = PurchaseOrder::create([
                            'partner_id' => $data['partner_id'],
                            'order_date' => now(),
                            'status' => 'draft',
                        ]);

                        $purchaseOrder->purchaseOrderItems()->createMany($lines);
                        $purchaseOrder->recalculateTotals();

                        Notification::make()
                            ->title('Purchase Order Generated')
                            ->success()
                            ->send();

                        return $purchaseOrder;
                    });

                    return redirect(EditPurchaseOrder::getUrl(['record' => $purchaseOrder]));
                } catch (\Exception $e) {
                    Notification::make()
                        ->title('Error Generating PO')
                        ->body($e->getMessage())
                        ->danger()
                        ->send();
                }
            });
    }

    public static function delete(): DeleteAction
    {
        return DeleteAction::make()
            ->visible(fn (?JobOrder $record): bool => $record !== null && (string) $record->status === 'draft');
    }
}
