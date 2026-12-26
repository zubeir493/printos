<?php

namespace App\Filament\Finance\Widgets;

use App\Filament\Widgets\Concerns\RequiresFinanceDashboard;
use App\Models\SalesOrder;
use LaravelDaily\FilaWidgets\Data\CompletionRateWidgetData;
use LaravelDaily\FilaWidgets\Widgets\CompletionRateWidget;

class OrderCollectionRateWidget extends CompletionRateWidget
{
    use RequiresFinanceDashboard;

    protected static ?int $sort = 4;

    protected ?string $widgetLabel = 'Order Collection Rate';

    protected function getData(): CompletionRateWidgetData
    {
        $total = SalesOrder::query()->whereNotIn('status', ['draft', 'cancelled', 'void'])->count();
        $collected = SalesOrder::query()->whereNotIn('status', ['draft', 'cancelled', 'void'])->where('payment_status', 'paid')->count();

        if ($total === 0) {
            return new CompletionRateWidgetData(0, isEmpty: true);
        }

        return new CompletionRateWidgetData(
            value: round(($collected / $total) * 100, 1),
            description: "{$collected} of {$total} orders paid in full",
        );
    }

    protected function getThresholds(): array
    {
        return [
            ['threshold' => 60, 'color' => 'danger', 'label' => 'Weak'],
            ['threshold' => 85, 'color' => 'warning', 'label' => 'Follow up'],
            ['threshold' => 100, 'color' => 'success', 'label' => 'Healthy'],
        ];
    }
}
