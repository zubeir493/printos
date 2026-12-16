<?php

namespace App\Filament\Widgets;

use App\Filament\Resources\Invoices\InvoiceResource;
use App\Filament\Support\PanelAccess;
use App\Models\Invoice;
use App\Support\Money;
use App\Support\Permissions;
use Filament\Widgets\Widget;

class OverdueCollectionsWidget extends Widget
{
    protected string $view = 'filament.widgets.overdue-collections-widget';

    public static function canView(): bool
    {
        return in_array(static::class, Permissions::dashboardWidgets(), true)
            && PanelAccess::canSeeMoneyValues() && InvoiceResource::canViewAny()
            && Permissions::allows('invoices', 'view');
    }

    protected function getViewData(): array
    {
        $overdue = InvoiceResource::getEloquentQuery()
            ->withoutEagerLoads()
            ->overdue()
            ->whereIn('invoice_type', ['sales', 'service'])
            ->where('status', '!=', 'draft');

        return [
            'balance' => (clone $overdue)->sum('balance_due'),
            'currency' => Money::currencyCode(),
            'invoices' => $overdue->with('partner:id,name')
                ->orderByDesc('balance_due')->orderBy('due_date')->orderBy('id')
                ->limit(5)->get()->filter(fn (Invoice $invoice): bool => InvoiceResource::canView($invoice)),
            'url' => InvoiceResource::getUrl(),
        ];
    }
}
