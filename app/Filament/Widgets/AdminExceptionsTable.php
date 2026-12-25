<?php

namespace App\Filament\Widgets;

use App\Filament\Support\PanelAccess;
use App\Models\JobOrder;
use App\Support\Money;
use Filament\Tables;
use Filament\Tables\Table;
use Filament\Widgets\TableWidget as BaseWidget;

class AdminExceptionsTable extends BaseWidget
{
    protected static ?int $sort = 4;

    protected int|string|array $columnSpan = 'full';

    protected static ?string $heading = 'Executive Exceptions';

    public function table(Table $table): Table
    {
        return $table
            ->query(
                JobOrder::query()
                    ->with(['partner', 'productionMovements'])
                    ->whereNotIn('status', ['completed', 'cancelled'])->whereNull('production_completed_at')
                    ->orderByRaw('CASE WHEN production_due_date IS NULL THEN 1 ELSE 0 END')
                    ->orderBy('production_due_date')
                    ->limit(8)
            )
            ->searchable(false)
            ->columns([
                Tables\Columns\TextColumn::make('job_order_number')
                    ->label('Job Order')
                    ->searchable(),
                Tables\Columns\TextColumn::make('partner.name')
                    ->label('Customer')
                    ->searchable(),
                Tables\Columns\TextColumn::make('production_due_date')
                    ->label('Due')
                    ->date()
                    ->color(fn ($state) => $state && $state->isBefore(today()) ? 'danger' : 'warning'),
                Tables\Columns\TextColumn::make('quantity')
                    ->label('Tasks')
                    ->state(fn (JobOrder $record) => $record->quantity)
                    ->alignEnd(),
                Tables\Columns\TextColumn::make('total')
                    ->label('Value')
                    ->alignEnd()
                    ->formatStateUsing(fn ($state) => Money::format($state))->visible(fn (): bool => PanelAccess::canViewJobPrices()),
                Tables\Columns\TextColumn::make('status')
                    ->badge(),
            ])
            ->defaultSort('production_due_date', 'desc')
            ->paginated(false);
    }
}
