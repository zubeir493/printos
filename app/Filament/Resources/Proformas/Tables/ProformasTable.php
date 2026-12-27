<?php

namespace App\Filament\Resources\Proformas\Tables;

use App\Filament\Resources\Proformas\Actions\ProformaActions;
use App\Filament\Resources\Proformas\ProformaResource;
use App\Filament\Support\PanelAccess;
use App\Filament\Tables\Filters\DateRangeFilter;
use App\Models\Proforma;
use App\Support\Money;
use Filament\Actions\BulkActionGroup;
use Filament\Actions\DeleteBulkAction;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

class ProformasTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->deferLoading()
            ->columns([
                TextColumn::make('proforma_number')
                    ->label('Proforma #')
                    ->searchable()
                    ->sortable()
                    ->weight('bold')
                    ->color('primary')
                    ->description(fn (Proforma $record): string => $record->partner?->name ?? 'Internal Job'),
                TextColumn::make('status')
                    ->badge()
                    ->color(fn (string $state): string => match ($state) {
                        'draft' => 'gray',
                        'sent' => 'info',
                        'accepted' => 'success',
                        'expired', 'rejected' => 'danger',
                        default => 'gray',
                    })
                    ->formatStateUsing(fn (string $state): string => str($state)->headline()->value()),
                TextColumn::make('expiry_date')
                    ->date()
                    ->sortable()
                    ->color(fn (Proforma $record): ?string => $record->expiry_date->isBefore(today()) && ! in_array($record->status, ['accepted', 'rejected'], true) ? 'danger' : null),
                TextColumn::make('total')
                    ->formatStateUsing(fn ($state): string => Money::format($state))
                    ->visible(fn () => PanelAccess::canSeeMoneyValues())
                    ->sortable(),
            ])
            ->filters([
                DateRangeFilter::make('issue_date_range', 'issue_date', 'Issue date'),

                SelectFilter::make('status')
                    ->query(function (Builder $query, array $data): Builder {
                        $status = $data['value'] ?? null;

                        return match ($status) {
                            'expired' => $query->where(fn ($q) => $q->where('status', 'expired')->orWhere(fn ($past) => $past->whereIn('status', ['draft', 'sent'])->whereDate('expiry_date', '<', today()))),
                            'draft','sent' => $query->where('status', $status)->whereDate('expiry_date', '>=', today()),
                            null,'' => $query,
                            default => $query->where('status', $status),
                        };
                    })
                    ->options([
                        'draft' => 'Draft',
                        'sent' => 'Sent',
                        'accepted' => 'Accepted',
                        'expired' => 'Expired',
                        'rejected' => 'Rejected',
                    ]),
                SelectFilter::make('job_type')
                    ->options([
                        'books' => 'Books',
                        'packages' => 'Packages',
                        'labels' => 'Labels',
                        'vouchers' => 'Vouchers',
                    ]),
            ])
            ->defaultSort('created_at', 'desc')
            ->recordUrl(ProformaResource::recordViewUrl(...))
            ->recordActions([
                ProformaActions::make(),
            ])
            ->toolbarActions([
                BulkActionGroup::make([
                    DeleteBulkAction::make(),
                ]),
            ]);
    }
}
