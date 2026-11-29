<?php

namespace App\Notifications\Concerns;

use Filament\Actions\Action;
use Illuminate\Support\Facades\Route;

trait RoutesNotificationClicks
{
    protected function notificationUrl(object $notifiable): string
    {
        return $this->panelDashboardUrl($notifiable);
    }

    /**
     * @return array<int, Action>
     */
    protected function databaseActions(object $notifiable, string $label = 'Open'): array
    {
        return [
            Action::make('view')
                ->label($label)
                ->url($this->notificationUrl($notifiable))
                ->markAsRead(),
        ];
    }

    /**
     * @param  array<string, mixed>  $parameters
     */
    protected function resourceUrl(object $notifiable, string $resource, string $page, array $parameters = []): string
    {
        $routeName = "filament.admin.resources.{$resource}.{$page}";

        return Route::has($routeName) ? route($routeName, $parameters) : $this->panelDashboardUrl($notifiable);
    }

    protected function panelDashboardUrl(object $notifiable): string
    {
        return route('filament.admin.pages.dashboard');
    }
}
