<?php

namespace App\Filament\Widgets;

use App\Filament\Resources\SalesOrders\SalesOrderResource;
use App\Filament\Support\PanelAccess;
use App\Models\SalesOrder;
use App\Support\Money;
use App\Support\Permissions;
use Filament\Widgets\Widget;
use Illuminate\Support\Facades\DB;

class OverdueCollectionsWidget extends Widget
{
    protected string $view = 'filament.widgets.overdue-collections-widget';

    public static function canView(): bool
    {
        return in_array(static::class, Permissions::dashboardWidgets(), true)
            && PanelAccess::canSeeMoneyValues() && SalesOrderResource::canViewAny()
            && Permissions::allows('sales-orders', 'view');
    }

    protected function getViewData(): array
    {
        $overdue = SalesOrderResource::getEloquentQuery()->withoutEagerLoads()->overdue()
            ->orderByDesc('outstanding')->orderBy('due_date')->orderBy('id');
        $balance = (clone $overdue)->reorder()->toBase();

        return [
            'balance' => DB::query()->fromSub($balance, 'overdue')->sum('outstanding'),
            'currency' => Money::currencyCode(),
            'orders' => $overdue->with('partner:id,name')->limit(5)->get()->filter(fn (SalesOrder $order): bool => SalesOrderResource::canView($order)),
            'url' => SalesOrderResource::getUrl(),
        ];
    }
}
