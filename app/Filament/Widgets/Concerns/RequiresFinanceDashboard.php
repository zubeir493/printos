<?php

namespace App\Filament\Widgets\Concerns;

use App\Filament\Support\PanelAccess;
use App\Support\Permissions;

trait RequiresFinanceDashboard
{
    public static function canView(): bool
    {
        return in_array(static::class, Permissions::dashboardWidgets(), true)
            && PanelAccess::canSeeMoneyValues() && PanelAccess::canAccessFinanceSection();
    }
}
