<?php

namespace App\Filament\Pages;

use App\Support\Permissions;
use Filament\Pages\Dashboard as BaseDashboard;

class Dashboard extends BaseDashboard
{
    public function getWidgets(): array
    {
        return Permissions::dashboardWidgets();
    }
}
