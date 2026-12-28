<?php

namespace App\Filament\Resources\JobOrders\RelationManagers;

use App\Filament\Support\MaterialRequestActionForms;
use App\Models\MaterialRequest;
use App\Services\MaterialIssueService;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Actions\BulkActionGroup;
use Filament\Actions\CreateAction;
use Filament\Actions\DeleteAction;
use Filament\Actions\DeleteBulkAction;
use Filament\Actions\EditAction;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Schemas\Schema;
use Filament\Tables;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Gate;

class MaterialRequestsRelationManager extends RelationManager
{
    protected static string $relationship = 'materialRequests';

    protected static ?string $recordTitleAttribute = 'id';

    public function form(Schema $schema): Schema
    {
        return $schema
            ->components([
                Select::make('inventory_item_id')
                    ->relationship('inventoryItem', 'name')
                    ->required(),
                TextInput::make('required_quantity')
                    ->label('Required Quantity')
                    ->numeric()
                    ->required()
                    ->default(function () {
                        // Auto-set from JobOrder quantity
                        $owner = $this->getOwnerRecord();

                        return $owner ? $owner->quantity : 0;
                    })
                    ->helperText('This is the quantity required for the task'),
                TextInput::make('requested_quantity')
                    ->label('Requested Quantity')
                    ->numeric()
                    ->required()
                    ->default(0),
                TextInput::make('issued_quantity')
                    ->numeric()
                    ->disabled()
                    ->dehydrated(false)
                    ->default(0),
                Textarea::make('reason')
                    ->label('Reason for Request')
                    ->placeholder('Please explain why this material is needed...')
                    ->required()
                    ->helperText('Provide a clear reason for this material request')
                    ->rows(3)
                    ->columnSpanFull(),
            ]);
    }

    public function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query): Builder => $query->with(['jobOrder', 'inventoryItem']))
            ->recordTitleAttribute('id')
            ->columns([
                Tables\Columns\TextColumn::make('inventoryItem.name')->label('Material'),
                Tables\Columns\TextColumn::make('created_at')
                    ->label('Date')
                    ->date()
                    ->sortable(),
                Tables\Columns\TextColumn::make('required_quantity')->label('Required'),
                Tables\Columns\TextColumn::make('requested_quantity')->label('Requested'),
                Tables\Columns\TextColumn::make('issued_quantity')->label('Issued'),
                Tables\Columns\TextColumn::make('reason')
                    ->label('Reason')
                    ->limit(50)
                    ->tooltip(function (Tables\Columns\TextColumn $column): ?string {
                        return $column->getState();
                    }),
                Tables\Columns\TextColumn::make('pendingIssueApprovals_count')
                    ->label('Pending Approvals')
                    ->counts('pendingIssueApprovals'),
            ])
            ->filters([
                //
            ])
            ->headerActions([
                CreateAction::make(),
            ])
            ->recordActions([
                ActionGroup::make([
                    EditAction::make(),
                    DeleteAction::make(),
                    Action::make('issue')
                        ->authorize(fn ($record): bool => $record->jobOrder !== null && Gate::allows('manageMaterials', $record->jobOrder) && ! $record->jobOrder->production_completed_at)
                        ->label('Issue')
                        ->icon('heroicon-o-archive-box-arrow-down')
                        ->color('gray')
                        ->modalHeading(fn (MaterialRequest $record): string => 'Issue '.($record->inventoryItem?->name ?? 'Material'))
                        ->modalWidth('lg')
                        ->visible(fn ($record) => $record->requested_quantity > $record->issued_quantity && ! $record->pendingIssueApprovals()->exists())
                        ->form([
                            MaterialRequestActionForms::warehouseSelect(),
                            MaterialRequestActionForms::singleIssueQuantityInput(),
                        ])
                        ->action(function ($record, array $data) {
                            try {
                                $result = app(MaterialIssueService::class)->issue($record, (int) $data['warehouse_id'], (float) $data['quantity'], auth()->user());

                                Notification::make()
                                    ->title($result['status'] === 'pending_approval' ? 'Over-issue sent for approval' : 'Materials issued successfully')
                                    ->success()
                                    ->send();
                            } catch (\Exception $e) {
                                Notification::make()
                                    ->title('Error issuing materials')
                                    ->body($e->getMessage())
                                    ->danger()
                                    ->persistent()
                                    ->send();
                            }
                        }),
                ]),
            ])
            ->toolbarActions([
                BulkActionGroup::make([
                    DeleteBulkAction::make(),
                ]),
            ]);
    }
}
