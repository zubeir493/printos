<?php

namespace App\Filament\Resources\Partners\RelationManagers;

use App\Filament\Resources\JobOrders\Actions\JobOrderActions;
use App\Filament\Resources\JobOrders\JobOrderResource;
use App\Filament\Support\PanelAccess;
use App\Filament\Tables\Filters\DateRangeFilter;
use Filament\Actions\ActionGroup;
use Filament\Actions\AssociateAction;
use Filament\Actions\BulkActionGroup;
use Filament\Actions\CreateAction;
use Filament\Actions\DeleteAction;
use Filament\Actions\DeleteBulkAction;
use Filament\Actions\DissociateAction;
use Filament\Actions\DissociateBulkAction;
use Filament\Actions\EditAction;
use Filament\Actions\ViewAction;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

class JobOrdersRelationManager extends RelationManager
{
    protected static string $relationship = 'JobOrders';

    protected static ?string $title = 'Job History / Reorder';

    public function form(Schema $schema): Schema
    {
        return $schema
            ->components([
                TextInput::make('job_order_number')
                    ->required(),
                TextInput::make('job_type')
                    ->required(),
                Textarea::make('services')
                    ->required()
                    ->columnSpanFull(),
                DatePicker::make('submission_date')
                    ->required(),
                Textarea::make('remarks')
                    ->columnSpanFull(),
                TextInput::make('status')
                    ->required(),
            ]);
    }

    public function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query): Builder => $query
                ->with(['components', ...(PanelAccess::canSeeMoneyValues() ? ['salesOrderItem:id,unit_price', 'costEstimate:id,unit_price'] : [])])
                ->withCount('components'))
            ->recordTitleAttribute('job_order_number')
            ->columns([
                TextColumn::make('job_order_number')
                    ->label('Job Ticket')
                    ->description(fn ($record): ?string => $record->is_repeat ? 'Repeat job' : null)
                    ->searchable()
                    ->weight('bold'),
                TextColumn::make('name')
                    ->label('Work Item')
                    ->searchable(),
                TextColumn::make('job_type')
                    ->badge()
                    ->formatStateUsing(fn (?string $state): string => str((string) $state)->headline()->value())
                    ->searchable(),
                TextColumn::make('quantity')
                    ->numeric(),
                TextColumn::make('components_count')
                    ->label('Parts'),
                TextColumn::make('submission_date')
                    ->date()
                    ->sortable(),
                TextColumn::make('status')
                    ->badge()
                    ->color(fn (string $state): string => match ($state) {
                        'design' => 'primary', 'production' => 'info',
                        'completed' => 'success',
                        'cancelled' => 'danger',
                        default => 'gray',
                    }),
            ])
            ->filters([
                DateRangeFilter::make('submission_date_range', 'submission_date', 'Submission date'),
            ])
            ->defaultSort('submission_date', 'desc')
            ->headerActions([
                CreateAction::make()
                    ->url(fn (): string => JobOrderResource::getUrl('create')),
                AssociateAction::make(),
            ])
            ->recordActions([
                JobOrderActions::reorder(),
                ActionGroup::make([
                    ViewAction::make()
                        ->url(fn ($record): string => JobOrderResource::getUrl('view', ['record' => $record])),
                    EditAction::make()
                        ->url(fn ($record): string => JobOrderResource::getUrl('edit', ['record' => $record])),
                    DissociateAction::make(),
                    DeleteAction::make(),
                ]),
            ])
            ->toolbarActions([
                BulkActionGroup::make([
                    DissociateBulkAction::make(),
                    DeleteBulkAction::make(),
                ]),
            ]);
    }
}
