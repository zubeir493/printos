<?php

namespace App\Filament\Widgets;

use App\Filament\Resources\Artworks\ArtworkResource;
use App\Filament\Resources\JobOrders\JobOrderResource;
use App\Filament\Resources\PurchaseOrders\PurchaseOrderResource;
use App\Support\Permissions;
use Filament\Widgets\Widget;
use LaravelDaily\FilaWidgets\Data\BreakdownItemData;
use LaravelDaily\FilaWidgets\Data\BreakdownWidgetData;

class OperationalBottlenecksWidget extends Widget
{
    protected string $view = 'filament.widgets.operational-bottlenecks-widget';

    public static function canView(): bool
    {
        return in_array(static::class, Permissions::dashboardWidgets(), true)
            && (JobOrderResource::canViewAny() || ArtworkResource::canViewAny() || PurchaseOrderResource::canViewAny());
    }

    protected function getData(): BreakdownWidgetData
    {
        $rows = [];

        if (JobOrderResource::canViewAny()) {
            $stages = [
                'draft' => ['Draft jobs', 'heroicon-o-document-text'],
                'design' => ['Jobs in design', 'heroicon-o-swatch'],
                'production' => ['Jobs in production', 'heroicon-o-printer'],
            ];
            $jobs = JobOrderResource::getEloquentQuery()->select('status')
                ->whereIn('status', array_keys($stages))->whereNull('production_completed_at')
                ->selectRaw('COUNT(*) as amount')->groupBy('status')->toBase()->pluck('amount', 'status');

            foreach ($stages as $status => [$label, $icon]) {
                $rows[] = new BreakdownItemData(
                    $label, $jobs[$status] ?? 0, icon: $icon,
                    url: JobOrderResource::getUrl(parameters: ['filters' => ['status' => ['value' => $status]]]),
                );
            }
        }

        if (ArtworkResource::canViewAny()) {
            $rows[] = new BreakdownItemData(
                'Pending artwork', ArtworkResource::getEloquentQuery()->where('is_approved', false)->count(),
                icon: 'heroicon-o-photo',
                url: ArtworkResource::getUrl(parameters: ['filters' => ['is_approved' => ['value' => '0']]]),
            );
        }

        if (PurchaseOrderResource::canViewAny()) {
            $rows[] = new BreakdownItemData(
                'Open purchase orders', PurchaseOrderResource::getEloquentQuery()->whereIn('status', ['draft', 'approved'])->count(),
                icon: 'heroicon-o-shopping-cart',
                url: PurchaseOrderResource::getUrl(parameters: ['filters' => ['open' => ['isActive' => 1]]]),
            );
        }

        return new BreakdownWidgetData($rows);
    }

    protected function getViewData(): array
    {
        return ['rows' => $this->getData()->items];
    }
}
