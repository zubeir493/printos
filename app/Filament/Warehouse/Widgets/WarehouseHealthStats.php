<?php

namespace App\Filament\Warehouse\Widgets;

use App\Models\Dispatch;
use App\Models\InventoryBalance;
use App\Models\InventoryItem;
use App\Models\PurchaseOrder;
use App\Support\WarehouseAccess;
use Carbon\Carbon;
use Filament\Widgets\StatsOverviewWidget as BaseWidget;
use Filament\Widgets\StatsOverviewWidget\Stat;
use Illuminate\Database\Eloquent\Builder;

class WarehouseHealthStats extends BaseWidget
{
    protected static ?int $sort = 1;

    protected ?string $pollingInterval = null;

    protected function getStats(): array
    {
        // 1. Dead Stock Risk
        // Items with positive balance but NO movements in 90 days
        $deadStockCount = InventoryItem::whereHas('inventoryBalances', function (Builder $query): void {
            WarehouseAccess::scope($query, 'inventory_balances.warehouse_id')->where('quantity_on_hand', '>', 0);
        })
            ->whereDoesntHave('stockMovements', function (Builder $query): void {
                WarehouseAccess::scope($query, 'stock_movements.warehouse_id')->where('movement_date', '>=', now()->subDays(90));
            })
            ->count();

        // 2. Dispatch Throughput Today
        $dispatchesToday = WarehouseAccess::scope(Dispatch::query(), 'dispatches.warehouse_id')
            ->whereDate('created_at', Carbon::today())->count();

        // 3. Low Stock Items
        $lowStockCount = WarehouseAccess::scope(InventoryBalance::query(), 'inventory_balances.warehouse_id')
            ->select('inventory_item_id')
            ->groupBy('inventory_item_id')
            ->havingRaw('SUM(quantity_on_hand) < 10')
            ->count();
        $pendingReceipts = PurchaseOrder::query()
            ->where('status', 'approved')
            ->whereDoesntHave('goodsReceipts')
            ->count();

        return [
            Stat::make('Dead Stock Risk', $deadStockCount.' Items')
                ->description('No movement in 90+ days')
                ->descriptionIcon('heroicon-m-exclamation-circle')
                ->color($deadStockCount > 10 ? 'danger' : 'success'),

            Stat::make('Outbound Today', $dispatchesToday)
                ->description('Dispatches leaving today')
                ->descriptionIcon('heroicon-m-truck')
                ->color('primary'),

            Stat::make('Low Stock Alerts', $lowStockCount)
                ->description('Items nearing depletion')
                ->color($lowStockCount > 0 ? 'warning' : 'success'),

            Stat::make('Pending Receipts', $pendingReceipts)
                ->description('Approved POs without receipts')
                ->descriptionIcon('heroicon-m-inbox-arrow-down')
                ->color($pendingReceipts > 0 ? 'warning' : 'success'),
        ];
    }
}
