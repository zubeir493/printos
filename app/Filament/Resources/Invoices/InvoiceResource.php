<?php

namespace App\Filament\Resources\Invoices;

use App\Filament\Resources\Invoices\Pages\CreateInvoice;
use App\Filament\Resources\Invoices\Pages\EditInvoice;
use App\Filament\Resources\Invoices\Pages\ListInvoices;
use App\Filament\Resources\Invoices\Pages\ViewInvoice;
use App\Filament\Resources\Invoices\Schemas\InvoiceForm;
use App\Filament\Resources\Invoices\Tables\InvoicesTable;
use App\Filament\Support\PanelAccess;
use App\Filament\Support\PermissionResource;
use App\Models\Invoice;
use App\Support\Money;
use BackedEnum;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Cache;

class InvoiceResource extends PermissionResource
{
    public const string NAVIGATION_BADGE_CACHE_KEY = 'navigation_badge:invoices:overdue';

    protected static ?string $model = Invoice::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedReceiptPercent;

    protected static ?string $navigationLabel = 'Invoices';

    protected static ?int $navigationSort = 200;

    protected static function allowsViewAny(): bool
    {
        return static::permits('viewAny', PanelAccess::canAccessFinanceSection());
    }

    protected static function allowsCreate(): bool
    {
        return false;
    }

    protected static function allowsEdit(Model $record): bool
    {
        return $record->goods_receipt_id === null && ! isset($record->options['unmatched_receipt_id']);
    }

    public static function getGloballySearchableAttributes(): array
    {
        return ['invoice_number', 'partner.name'];
    }

    public static function getGlobalSearchResultTitle(Model $record): string
    {
        return $record->invoice_number;
    }

    public static function getGlobalSearchResultDetails(Model $record): array
    {
        return [
            'Partner' => $record->partner?->name,
            'Status' => ucfirst($record->status),
            'Total' => Money::format($record->total_amount),
        ];
    }

    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()->with(['partner', 'salesOrder', 'purchaseOrder', 'jobOrder', 'payment']);
    }

    public static function getGlobalSearchEloquentQuery(): Builder
    {
        if (! static::canViewAny()) {
            return static::getModel()::query()->whereRaw('1 = 0');
        }

        return parent::getGlobalSearchEloquentQuery()
            ->with(['partner']);
    }

    public static function getNavigationBadge(): ?string
    {
        $count = Cache::remember(
            self::NAVIGATION_BADGE_CACHE_KEY,
            60,
            fn (): int => static::getModel()::overdue()->count(),
        );

        return $count > 0 ? (string) $count : null;
    }

    public static function forgetNavigationBadgeCache(): void
    {
        Cache::forget(self::NAVIGATION_BADGE_CACHE_KEY);
    }

    public static function form(Schema $schema): Schema
    {
        return InvoiceForm::configure($schema);
    }

    public static function table(Table $table): Table
    {
        return InvoicesTable::configure($table);
    }

    public static function getPages(): array
    {
        return [
            'index' => ListInvoices::route('/'),
            'create' => CreateInvoice::route('/create'),
            'edit' => EditInvoice::route('/{record}/edit'),
            'view' => ViewInvoice::route('/{record}'),
        ];
    }
}
