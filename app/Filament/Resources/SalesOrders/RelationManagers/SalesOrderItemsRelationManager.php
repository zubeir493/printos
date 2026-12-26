<?php

namespace App\Filament\Resources\SalesOrders\RelationManagers;

use App\Filament\Resources\JobOrders\JobOrderResource;
use App\Filament\Resources\JobOrders\Schemas\JobOrderForm;
use App\Models\SalesOrderItem;
use App\Services\JobOrders\CreateJobTicket;
use Filament\Actions\Action;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TagsInput;
use Filament\Forms\Components\TextInput;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Support\Facades\Gate;

class SalesOrderItemsRelationManager extends RelationManager
{
    protected static string $relationship = 'salesOrderItems';

    public function table(Table $table): Table
    {
        return $table->columns([
            TextColumn::make('description')->placeholder(fn (SalesOrderItem $record): string => $record->inventoryItem?->name ?? 'Print line'),
            TextColumn::make('quantity')->numeric(),
            TextColumn::make('unit_price')->numeric(2),
            TextColumn::make('total')->numeric(2),
            TextColumn::make('jobOrder.job_order_number')->label('Job Ticket'),
        ])->recordActions([
            Action::make('createJobTicket')->label('Create Job Ticket')->icon('heroicon-o-printer')
                ->authorize(fn (SalesOrderItem $record): bool => Gate::allows('update', $record->salesOrder))
                ->visible(fn (SalesOrderItem $record): bool => ! $record->inventory_item_id && ! $record->jobOrder && ! in_array($record->salesOrder->status, ['void', 'completed', 'cancelled'], true))
                ->modalWidth('6xl')
                ->schema([
                    Select::make('job_type')->options(['books' => 'Books', 'packages' => 'Packages', 'labels' => 'Labels', 'vouchers' => 'Vouchers'])->default('packages')->required(),
                    TextInput::make('size')->label('Finished size')->maxLength(255),
                    DatePicker::make('production_due_date')->required()->default(fn (SalesOrderItem $record) => $record->salesOrder->promised_delivery_date ?? today()->addWeek()),
                    Select::make('priority')->options(['low' => 'Low', 'normal' => 'Normal', 'high' => 'High', 'urgent' => 'Urgent'])->default('normal'),
                    Repeater::make('components')->schema(JobOrderForm::componentFields())->columns(6)->columnSpanFull()->default(fn (SalesOrderItem $record): array => [['name' => 'Main', 'net_sheets' => (int) $record->quantity, 'ups' => 1, 'waste_sheets' => 0, 'colors_front' => 0, 'colors_back' => 0]])->minItems(1)->required()->addActionLabel('Add component'),
                    TagsInput::make('finishing_summary')->columnSpanFull(),
                ])
                ->action(function (SalesOrderItem $record, array $data): void {
                    Gate::authorize('update', $record->salesOrder);
                    $job = app(CreateJobTicket::class)->handle($record, $data);
                    if (JobOrderResource::canView($job)) {
                        $this->redirect(JobOrderResource::getUrl('view', ['record' => $job]));
                    }
                }),
        ]);
    }
}
