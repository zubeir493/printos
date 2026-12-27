<?php

namespace App\Filament\Resources\JobOrders\Tables;

use App\Filament\Exports\JobOrderExporter;
use App\Filament\Resources\JobOrders\Actions\JobOrderActions;
use App\Filament\Support\JobQueue;
use App\Filament\Support\PanelAccess;
use App\Filament\Tables\Filters\DateRangeFilter;
use App\Support\Permissions;
use Filament\Actions\BulkActionGroup;
use Filament\Actions\ExportBulkAction;
use Filament\Support\Enums\FontWeight;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

class JobOrdersTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->deferLoading()
            ->columns([
                TextColumn::make('job_order_number')
                    ->label('Job Ticket')
                    ->description(fn ($record) => $record->isInternal() ? 'Internal job' : ($record->partner?->name ?? 'Client job'))
                    ->weight('bold')
                    ->color('primary')
                    ->searchable()
                    ->sortable(),
                TextColumn::make('name')->label('Work Item')->searchable(),
                TextColumn::make('quantity')->numeric(),
                TextColumn::make('status')
                    ->badge()
                    ->color(fn ($state) => match ((string) $state) {
                        'draft' => 'warning',
                        'design' => 'info', 'production' => 'primary',
                        'ready_for_dispatch' => 'success',
                        'completed' => 'success',
                        'cancelled' => 'danger',
                        default => 'gray',
                    })
                    ->weight(FontWeight::SemiBold)
                    ->formatStateUsing(fn ($state) => str((string) $state)->replace('_', ' ')->ucfirst()),
                TextColumn::make('production_due_date')
                    ->label('Production due')
                    ->state(fn ($record) => $record->production_due_date ?? ($record->uses_production_ticket ? null : $record->submission_date))
                    ->date()
                    ->sortable()
                    ->color(fn ($record, $state) => $state?->isBefore(today()) && ! in_array((string) $record->status, ['completed', 'cancelled']) ? 'danger' : null),
                TextColumn::make('priority')->badge(),
                TextColumn::make('components_count')->counts('components')->label('Parts'),
            ])
            ->filters([
                SelectFilter::make('work_queue')
                    ->options(JobQueue::class)
                    ->query(fn (Builder $query, array $data): Builder => JobQueue::tryFrom($data['value'] ?? '')?->apply($query) ?? $query),

                SelectFilter::make('production_mode')->label('Job source')->options(['make_to_order' => 'Client job', 'make_to_stock' => 'Internal job']),
                DateRangeFilter::make('submission_date_range', 'submission_date', 'Submission date'),

                SelectFilter::make('status')
                    ->options([
                        'draft' => 'Draft',
                        'design' => 'Design', 'production' => 'Production',
                        'ready_for_dispatch' => 'Ready for Dispatch',
                        'completed' => 'Completed',
                        'cancelled' => 'Cancelled',
                    ])
                    ->preload()
                    ->searchable(),
                Filter::make('late_jobs')
                    ->label('Late Job Orders')
                    ->query(fn ($query) => $query->late())
                    ->toggle(),
            ])
            ->defaultSort('submission_date', 'desc')
            ->recordActions([
                JobOrderActions::make(),
            ])
            ->bulkActions([
                BulkActionGroup::make([
                    ExportBulkAction::make()
                        ->exporter(JobOrderExporter::class)
                        ->visible(fn () => Permissions::allows('job-orders', 'exportBulk', PanelAccess::legacyRoleIs('admin', 'operations'))),
                ]),
            ]);
    }
}
