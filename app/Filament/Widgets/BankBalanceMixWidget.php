<?php

namespace App\Filament\Widgets;

use App\Filament\Resources\Banks\BankResource;
use App\Filament\Support\PanelAccess;
use App\Models\Bank;
use App\Support\Money;
use App\Support\Permissions;
use Filament\Widgets\Widget;
use LaravelDaily\FilaWidgets\Data\BreakdownWidgetData;

class BankBalanceMixWidget extends Widget
{
    protected string $view = 'filament.widgets.bank-balance-mix-widget';

    public static function canView(): bool
    {
        return in_array(static::class, Permissions::dashboardWidgets(), true)
            && PanelAccess::canSeeMoneyValues() && BankResource::canViewAny();
    }

    protected function getData(): BreakdownWidgetData
    {
        return BreakdownWidgetData::fromCollection(
            Bank::query()
                ->where('status', 'active')
                ->orderByDesc('current_balance')
                ->get(['name', 'current_balance']),
            labelKey: 'name',
            valueKey: 'current_balance',
        );
    }

    protected function getViewData(): array
    {
        $accounts = collect($this->getData()->items);

        return [
            'accounts' => $accounts->take(5),
            'count' => $accounts->count(),
            'balance' => $accounts->sum('value'),
            'largest' => $accounts->max(fn ($account): float => abs($account->value)) ?: 1,
            'currency' => Money::currencyCode(),
            'url' => BankResource::getUrl(),
        ];
    }
}
