<?php

namespace App\Filament\Resources\JobOrders\Tables;

use App\Filament\Exports\JobOrderExporter;
use App\Filament\Resources\JobOrders\Actions\JobOrderActions;
use App\Filament\Support\JobQueue;
use App\Filament\Support\PanelAccess;
use App\Filament\Tables\Filters\DateRangeFilter;
use App\Support\Money;
use App\Support\Permissions;
use App\UserRole;
use Filament\Actions\BulkActionGroup;
use Filament\Actions\ExportBulkAction;
use Filament\Support\Enums\FontWeight;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Filters\TernaryFilter;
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
                    ->label('Job Order')
                    ->description(fn ($record) => $record->isInternal() ? 'Internal job' : ($record->partner?->name ?? 'Client job'))
                    ->weight('bold')
                    ->color('primary')
                    ->searchable()
                    ->sortable(),
                TextColumn::make('name')->label('Work Item')->searchable(),
                TextColumn::make('quantity')->numeric(),
                TextColumn::make('production_status')->label('Production')
                    ->badge()
                    ->color(fn ($state) => match ((string) $state) {
                        'draft' => 'warning',
                        'design' => 'info', 'production' => 'primary',
                        'completed' => 'success',
                        'cancelled' => 'danger',
                        default => 'gray',
                    })
                    ->weight(FontWeight::SemiBold)
                    ->formatStateUsing(fn ($state) => ucfirst($state))
                    ->description(fn ($record) => $record->isInternal() && $record->production_status === 'completed' && ! $record->stock_received_at ? 'Awaiting stock receipt' : null),
                TextColumn::make('fulfillment_status')->label('Fulfillment')->badge()->formatStateUsing(fn ($state) => ucfirst($state))
                    ->color(fn ($state): string => in_array($state, ['received', 'delivered'], true) ? 'success' : 'gray'),
                TextColumn::make('financial_status')->label('Payment')->badge()->state(fn ($record) => $record->isInternal() ? null : $record->financial_status)
                    ->formatStateUsing(fn ($state) => ucfirst($state))->placeholder('—')->color(fn ($state): string => $state === 'paid' ? 'success' : 'warning')
                    ->visible(fn (): bool => PanelAccess::canViewJobPayments()),
                TextColumn::make('production_due_date')
                    ->label('Production due')
                    ->state(fn ($record) => $record->production_due_date ?? ($record->uses_production_ticket ? null : $record->submission_date))
                    ->date()
                    ->sortable()
                    ->color(fn ($record, $state) => $state?->isBefore(today()) && ! in_array($record->production_status, ['completed', 'cancelled']) ? 'danger' : null),
                TextColumn::make('total')
                    ->label('Payment Progress')
                    ->weight('bold')
                    ->state(fn ($record) => $record->isInternal() ? null : Money::format($record->paid_amount).'/'.Money::format($record->total))
                    ->placeholder('—')
                    ->description(fn ($record) => $record->isInternal() ? null : ($record->balance > 0
                        ? 'Balance: '.Money::format($record->balance)
                        : 'Paid in full'))
                    ->color(fn ($record): string => match (true) {
                        $record->balance <= 0 => 'success',
                        $record->paid_amount > 0 => 'warning',
                        default => 'danger',
                    })
                    ->weight(fn ($record): FontWeight => $record->balance <= 0
                        ? FontWeight::Bold
                        : FontWeight::SemiBold)
                    ->visible(fn (): bool => PanelAccess::canViewJobPayments() && PanelAccess::canViewJobPrices())
                    ->toggleable(isToggledHiddenByDefault: true)->sortable(),
            ])
            ->filters([
                SelectFilter::make('work_queue')
                    ->options(JobQueue::class)
                    ->query(fn (Builder $query, array $data): Builder => JobQueue::tryFrom($data['value'] ?? '')?->apply($query) ?? $query),
                SelectFilter::make('proforma_id')->relationship('proforma', 'proforma_number')->searchable(),
                SelectFilter::make('production_mode')->label('Job source')->options(['make_to_order' => 'Client job', 'make_to_stock' => 'Internal job']),
                DateRangeFilter::make('submission_date_range', 'submission_date', 'Submission date'),

                TernaryFilter::make('payment_status')
                    ->visible(fn (): bool => PanelAccess::canViewJobPayments())
                    ->label('Payment Status')
                    ->placeholder('All')
                    ->trueLabel('Pending Payments')
                    ->falseLabel('Fully Paid')
                    ->queries(
                        true: fn ($query) => $query->where('production_mode', 'make_to_order')->pendingPayment(),
                        false: fn ($query) => $query->where('production_mode', 'make_to_order')->fullyPaid(),
                    ),
                SelectFilter::make('status')->label('Production status')
                    ->default(fn (): ?string => auth()->user()?->hasOperationalRole(UserRole::Production) ? 'production' : null)
                    ->query(fn (Builder $query, array $data): Builder => filled($data['value'] ?? null) ? $query->forProductionStatus($data['value']) : $query)
                    ->options([
                        'draft' => 'Draft',
                        'design' => 'Design', 'production' => 'Production',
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
