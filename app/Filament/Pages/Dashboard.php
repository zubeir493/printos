<?php

namespace App\Filament\Pages;

use App\Filament\Resources\JobOrders\JobOrderResource;
use App\Filament\Resources\Payments\PaymentResource;
use App\Support\Permissions;
use Filament\Actions\Action;
use Filament\Pages\Dashboard as BaseDashboard;
use Filament\Support\Icons\Heroicon;
use Filament\Widgets\StatsOverviewWidget;

class Dashboard extends BaseDashboard
{
    public function getWidgets(): array
    {
        return collect(Permissions::dashboardWidgets())
            ->sortByDesc(fn (string $widget): bool => is_subclass_of($widget, StatsOverviewWidget::class))
            ->values()
            ->all();
    }

    public function getPageClasses(): array
    {
        return ['print-dashboard'];
    }

    public function getSubheading(): string
    {
        return today()->format('l, F j, Y');
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('recordPayment')
                ->label('Record payment')
                ->color('gray')
                ->icon(Heroicon::OutlinedBanknotes)
                ->visible(fn (): bool => PaymentResource::canCreate())
                ->url(fn (): string => PaymentResource::getUrl('create')),
            Action::make('newJob')
                ->label('New Job Ticket')
                ->icon(Heroicon::Plus)
                ->visible(fn (): bool => JobOrderResource::canCreate())
                ->url(fn (): string => JobOrderResource::getUrl('create')),
        ];
    }
}
