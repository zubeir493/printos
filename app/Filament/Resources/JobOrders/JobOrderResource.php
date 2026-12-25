<?php

namespace App\Filament\Resources\JobOrders;

use App\Filament\Resources\JobOrders\Pages\CreateJobOrder;
use App\Filament\Resources\JobOrders\Pages\EditJobOrder;
use App\Filament\Resources\JobOrders\Pages\ListJobOrders;
use App\Filament\Resources\JobOrders\RelationManagers\PaymentsRelationManager;
use App\Filament\Resources\JobOrders\Schemas\JobOrderForm;
use App\Filament\Resources\JobOrders\Tables\JobOrdersTable;
use App\Filament\Support\PanelAccess;
use App\Filament\Support\PermissionResource;
use App\Models\JobOrder;
use App\Support\Money;
use App\UserRole;
use BackedEnum;
use Filament\GlobalSearch\Actions\Action;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Cache;

class JobOrderResource extends PermissionResource
{
    protected static ?string $model = JobOrder::class;

    protected static bool $canCreateAnother = false;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedBriefcase;

    protected static ?int $navigationSort = 20;

    public static function getGlobalSearchActions(Model $record): array
    {
        return array_values(array_filter([
            static::canView($record) ? Action::make('view')
                ->label('View')
                ->url(static::getUrl('view', ['record' => $record])) : null,
            static::canEdit($record) ? Action::make('edit')
                ->label('Edit')
                ->url(static::getUrl('edit', ['record' => $record])) : null,
        ]));
    }

    public static function getNavigationBadge(): ?string
    {
        $user = auth()->user();

        if ($user?->hasOperationalRole(UserRole::Design)) {
            $count = Cache::remember(
                "navigation_badge:job_orders:design:{$user->id}",
                60,
                fn (): int => static::getModel()::inProgress()
                    ->where('designer_id', $user->id)
                    ->count(),
            );
        } elseif ($user?->hasOperationalRole(UserRole::Typist)) {
            $count = Cache::remember(
                "navigation_badge:job_orders:typist:{$user->id}",
                60,
                fn (): int => static::getModel()::inProgress()
                    ->where('typist_id', $user->id)
                    ->count(),
            );
        } elseif ($user?->hasOperationalRole(UserRole::Production)) {
            $count = Cache::remember(
                'navigation_badge:job_orders:production',
                60,
                fn (): int => static::getModel()::inProgress()
                    ->where('status', 'production')
                    ->whereNull('production_completed_at')
                    ->count(),
            );
        } else {
            $count = Cache::remember(
                'navigation_badge:job_orders:all',
                60,
                fn (): int => static::getModel()::inProgress()->count(),
            );
        }

        return $count > 0 ? (string) $count : null;
    }

    public static function forgetNavigationBadgeCache(?JobOrder $jobOrder = null): void
    {
        Cache::forget('navigation_badge:job_orders:all');
        Cache::forget('navigation_badge:job_orders:production');

        if (! $jobOrder) {
            return;
        }

        foreach (array_unique(array_filter([
            $jobOrder->designer_id,
            $jobOrder->getRawOriginal('designer_id'),
        ])) as $designerId) {
            Cache::forget("navigation_badge:job_orders:design:{$designerId}");
        }

        foreach (array_unique(array_filter([
            $jobOrder->typist_id,
            $jobOrder->getRawOriginal('typist_id'),
        ])) as $typistId) {
            Cache::forget("navigation_badge:job_orders:typist:{$typistId}");
        }
    }

    public static function form(Schema $schema): Schema
    {
        return JobOrderForm::configure($schema);
    }

    public static function table(Table $table): Table
    {
        return JobOrdersTable::configure($table)
            ->recordUrl(static::recordViewUrl(...));
    }

    public static function getRelations(): array
    {
        $relations = [
            RelationManagers\ArtworksRelationManager::class,
            RelationManagers\TextFilesRelationManager::class,
        ];
        if (! auth()->user()?->hasOperationalRole(UserRole::Design) && ! auth()->user()?->hasOperationalRole(UserRole::Typist)) {
            $relations[] = RelationManagers\MaterialRequestsRelationManager::class;
        }

        if (PanelAccess::canViewJobPayments()) {
            $relations[] = PaymentsRelationManager::class;
        }

        return $relations;
    }

    public static function getPages(): array
    {
        return [
            'index' => ListJobOrders::route('/'),
            'create' => CreateJobOrder::route('/create'),
            'view' => Pages\ViewJobOrder::route('/{record}'),
            'edit' => EditJobOrder::route('/{record}/edit'),
        ];
    }

    public static function getGloballySearchableAttributes(): array
    {
        return ['job_order_number', 'name', 'partner.name'];
    }

    public static function getGlobalSearchResultTitle($record): string
    {
        return $record->job_order_number;
    }

    public static function getGlobalSearchResultDetails($record): array
    {
        return array_filter([
            'Customer' => $record->partner?->name,
            'Status' => ucfirst($record->production_status),
            'Total' => $record->isInternal() || ! PanelAccess::canViewJobPrices() ? null : Money::format($record->total),
        ]);
    }

    public static function getRecordRouteBindingEloquentQuery(): Builder
    {
        return static::getEloquentQuery(activeProductionOnly: false);
    }

    public static function getEloquentQuery(bool $activeProductionOnly = true): Builder
    {
        $query = parent::getEloquentQuery()->with(['partner', 'designer', 'typist', 'proforma', 'costEstimate', 'outputInventoryItem', 'productionWarehouse'])->withSum('productionMovements', 'quantity')->withSum(['dispatchItems as delivered_quantity_sum' => fn ($query) => $query->whereHas('dispatch', fn ($dispatch) => $dispatch->whereIn('status', ['completed', 'delivered']))], 'quantity')->withSum(['payments' => fn ($query) => $query->whereNull('voided_at')], 'amount');
        $user = auth()->user();
        if ($user?->hasOperationalRole(UserRole::Design)) {
            $query->where('designer_id', auth()->id())->whereNotIn('status', ['draft', 'cancelled']);
        }
        if ($user?->hasOperationalRole(UserRole::Typist)) {
            $query->where('typist_id', auth()->id())->where('status', '!=', 'cancelled');
        }
        if ($user?->hasOperationalRole(UserRole::Production)) {
            if ($activeProductionOnly) {
                $query->forProductionStatus('production');
            } else {
                $query->whereIn('status', ['production', 'completed']);
            }
        }

        return $query;
    }

    public static function getGlobalSearchEloquentQuery(): Builder
    {
        if (! static::canViewAny()) {
            return static::getModel()::query()->whereRaw('1 = 0');
        }

        return parent::getGlobalSearchEloquentQuery()
            ->with(['partner']);
    }
}
