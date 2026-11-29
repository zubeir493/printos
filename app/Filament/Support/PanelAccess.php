<?php

namespace App\Filament\Support;

use App\Support\Permissions;

class PanelAccess
{
    public static function canAccessWarehouseSection(): bool
    {
        return Permissions::allows('data-visibility', 'warehouse', self::legacyRoleIs('admin', 'warehouse'));
    }

    public static function canAccessFinanceSection(): bool
    {
        return Permissions::allows('data-visibility', 'finance', self::legacyRoleIs('admin', 'finance'));
    }

    public static function canManageBidBonds(): bool
    {
        return self::legacyRoleIs('admin');
    }

    public static function canSeeMoneyValues(): bool
    {
        return Permissions::allows('data-visibility', 'money', self::legacyRoleIs('admin', 'finance', 'operations'));
    }

    public static function canApproveMaterialOverIssues(): bool
    {
        return self::legacyRoleIs('admin', 'operations');
    }

    public static function canManageJobOrders(): bool
    {
        return self::legacyRoleIs('admin', 'operations');
    }

    public static function canManagePartners(): bool
    {
        return self::legacyRoleIs('admin', 'operations');
    }

    public static function canManagePurchaseOrders(): bool
    {
        return self::legacyRoleIs('admin', 'operations');
    }

    public static function canManageSalesOrders(): bool
    {
        return self::legacyRoleIs('admin', 'finance', 'sales', 'retail');
    }

    public static function legacyRoleIs(string ...$roles): bool
    {
        return in_array(Permissions::legacyRole()?->value, $roles, true);
    }
}
