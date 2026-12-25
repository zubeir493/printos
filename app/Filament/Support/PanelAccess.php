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
        return Permissions::allows('bids', 'send_bond', self::legacyRoleIs('admin'))
            || Permissions::allows('bids', 'return_bond', self::legacyRoleIs('admin'))
            || Permissions::allows('bids', 'send_performance_bond', self::legacyRoleIs('admin'))
            || Permissions::allows('bids', 'return_performance_bond', self::legacyRoleIs('admin'));
    }

    public static function canSeeMoneyValues(): bool
    {
        return Permissions::allows('data-visibility', 'money', self::legacyRoleIs('admin', 'finance', 'operations'));
    }

    public static function canViewJobPrices(): bool
    {
        return self::canSeeMoneyValues() && Permissions::allows('job-orders', 'view_selling_prices');
    }

    public static function canViewJobCosts(): bool
    {
        return self::canSeeMoneyValues() && Permissions::allows('job-orders', 'view_manufacturing_costs');
    }

    public static function canViewJobProfitability(): bool
    {
        return self::canViewJobPrices() && self::canViewJobCosts() && Permissions::allows('job-orders', 'view_profitability');
    }

    public static function canViewJobPayments(): bool
    {
        return self::canAccessFinanceSection() && Permissions::allows('job-orders', 'view_payments');
    }

    public static function canSetJobPrice(): bool
    {
        return self::canViewJobPrices() && Permissions::allows('job-orders', 'set_agreed_price');
    }

    public static function canApproveMaterialOverIssues(): bool
    {
        return Permissions::allows('material-issue-approvals', 'approve', self::legacyRoleIs('admin', 'operations'))
            || Permissions::allows('material-issue-approvals', 'reject', self::legacyRoleIs('admin', 'operations'));
    }

    public static function canManageJobOrders(): bool
    {
        return Permissions::allows('job-orders', 'create', self::legacyRoleIs('admin', 'operations'))
            || Permissions::allows('job-orders', 'update', self::legacyRoleIs('admin', 'operations'));
    }

    public static function canManagePartners(): bool
    {
        return Permissions::allows('partners', 'create', self::legacyRoleIs('admin', 'operations'))
            || Permissions::allows('partners', 'update', self::legacyRoleIs('admin', 'operations'));
    }

    public static function canManagePurchaseOrders(): bool
    {
        return Permissions::allows('purchase-orders', 'create', self::legacyRoleIs('admin', 'operations'))
            || Permissions::allows('purchase-orders', 'update', self::legacyRoleIs('admin', 'operations'));
    }

    public static function canManageSalesOrders(): bool
    {
        return Permissions::allows('sales-orders', 'create', self::legacyRoleIs('admin', 'finance', 'sales', 'retail'))
            || Permissions::allows('sales-orders', 'update', self::legacyRoleIs('admin', 'finance', 'sales', 'retail'));
    }

    public static function legacyRoleIs(string ...$roles): bool
    {
        return in_array(Permissions::legacyRole()?->value, $roles, true);
    }
}
