<?php

namespace App\Filament\Resources\Proformas;

use App\Filament\Resources\Proformas\Pages\CreateProforma;
use App\Filament\Resources\Proformas\Pages\EditProforma;
use App\Filament\Resources\Proformas\Pages\ListProformas;
use App\Filament\Resources\Proformas\Pages\ViewProforma;
use App\Filament\Resources\Proformas\Schemas\ProformaForm;
use App\Filament\Resources\Proformas\Tables\ProformasTable;
use App\Filament\Support\PanelAccess;
use App\Filament\Support\PermissionResource;
use App\Models\Proforma;
use BackedEnum;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

class ProformaResource extends PermissionResource
{
    protected static ?string $navigationLabel = 'Proformas';

    protected static ?string $model = Proforma::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedDocumentText;

    protected static function allowsViewAny(): bool
    {
        return static::permits('viewAny', PanelAccess::canSeeMoneyValues());
    }

    protected static function allowsCreate(): bool
    {
        return static::permits('create', PanelAccess::canSeeMoneyValues());
    }

    protected static function allowsEdit($record): bool
    {
        return $record?->status === 'draft' && ! $record->isEstimateBundle();
    }

    public static function form(Schema $schema): Schema
    {
        return ProformaForm::configure($schema);
    }

    public static function table(Table $table): Table
    {
        return ProformasTable::configure($table);
    }

    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()
            ->with(['partner', 'items', 'salesOrder']);
    }

    public static function getRelations(): array
    {
        return [
            //
        ];
    }

    public static function getPages(): array
    {
        return [
            'index' => ListProformas::route('/'),
            'create' => CreateProforma::route('/create'),
            'view' => ViewProforma::route('/{record}'),
            'edit' => EditProforma::route('/{record}/edit'),
        ];
    }
}
