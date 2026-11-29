<?php

namespace App\Filament\Resources\Bonds;

use App\Filament\Resources\Bonds\Pages\ListBonds;
use App\Filament\Resources\Bonds\Pages\ViewBond;
use App\Filament\Resources\Bonds\Schemas\BondInfolist;
use App\Filament\Resources\Bonds\Tables\BondsTable;
use App\Filament\Support\PanelAccess;
use App\Filament\Support\PermissionResource;
use App\Models\Bond;
use BackedEnum;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

class BondResource extends PermissionResource
{
    protected static ?string $model = Bond::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedShieldCheck;

    protected static ?string $navigationParentItem = 'Bids';

    protected static function allowsCreate(): bool
    {
        return false;
    }

    protected static function allowsEdit(Model $record): bool
    {
        return false;
    }

    protected static function allowsDelete(Model $record): bool
    {
        return false;
    }

    protected static function allowsViewAny(): bool
    {
        return static::permits('viewAny', PanelAccess::canAccessFinanceSection());
    }

    public static function infolist(Schema $schema): Schema
    {
        return BondInfolist::configure($schema);
    }

    public static function table(Table $table): Table
    {
        return BondsTable::configure($table)
            ->recordUrl(static::recordViewUrl(...));
    }

    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()
            ->with(['bid.partner', 'issuingPartner', 'bank']);
    }

    public static function getPages(): array
    {
        return [
            'index' => ListBonds::route('/'),
            'view' => ViewBond::route('/{record}'),
        ];
    }
}
