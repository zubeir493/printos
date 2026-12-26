<?php

namespace App\Filament\Resources\SalesOrders\RelationManagers;

use App\Filament\Resources\JobOrders\JobOrderResource;
use App\Models\JobOrder;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;

class JobOrdersRelationManager extends RelationManager
{
    protected static string $relationship = 'jobOrders';

    public function table(Table $table): Table
    {
        return $table->columns([
            TextColumn::make('job_order_number')->label('Ticket #'),
            TextColumn::make('name'),
            TextColumn::make('quantity'),
            TextColumn::make('status')->badge(),
            TextColumn::make('production_due_date')->date(),
        ])->recordUrl(fn (JobOrder $record): ?string => JobOrderResource::canView($record) ? JobOrderResource::getUrl('view', ['record' => $record]) : null);
    }
}
