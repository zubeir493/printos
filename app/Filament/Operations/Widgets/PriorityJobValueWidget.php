<?php

namespace App\Filament\Operations\Widgets;

use App\Filament\Widgets\Concerns\HasFilaWidgetMetrics;
use App\Models\JobOrder;
use LaravelDaily\FilaWidgets\Data\SparklineTableRowData;
use LaravelDaily\FilaWidgets\Data\SparklineTableWidgetData;
use LaravelDaily\FilaWidgets\Widgets\SparklineTableWidget;

class PriorityJobValueWidget extends SparklineTableWidget
{
    use HasFilaWidgetMetrics;

    protected static ?int $sort = 3;

    protected ?string $widgetLabel = 'Priority Jobs';

    protected function getData(): SparklineTableWidgetData
    {
        $periods = $this->comparisonPeriods();
        $priority = JobOrder::query()
            ->whereIn('priority', ['high', 'urgent'])
            ->whereNotIn('status', ['completed', 'cancelled']);
        $overdue = (clone $priority)->whereDate('due_date', '<', today());

        return SparklineTableWidgetData::fromRows(
            new SparklineTableRowData('Priority jobs', $this->countDuring($priority, $periods['current']), $this->countDuring($priority, $periods['previous']), $this->sparkline($priority, 'COUNT(*)', precision: 0), 'number', 0),
            new SparklineTableRowData('Finished quantity', $this->sumDuring($priority, $periods['current'], 'quantity'), $this->sumDuring($priority, $periods['previous'], 'quantity'), $this->sparkline($priority, 'SUM(quantity)', precision: 0), 'number', 0),
            new SparklineTableRowData('Overdue priority', $this->countDuring($overdue, $periods['current']), $this->countDuring($overdue, $periods['previous']), $this->sparkline($overdue, 'COUNT(*)', precision: 0), 'number', 0, color: 'danger'),
        );
    }
}
