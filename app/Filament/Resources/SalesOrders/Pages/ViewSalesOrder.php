<?php

namespace App\Filament\Resources\SalesOrders\Pages;

use App\Filament\Resources\SalesOrders\Actions\SalesOrderActions;
use App\Filament\Resources\SalesOrders\SalesOrderResource;
use App\Support\Money;
use Filament\Resources\Pages\ViewRecord;
use Illuminate\Contracts\Support\Htmlable;

class ViewSalesOrder extends ViewRecord
{
    protected static string $resource = SalesOrderResource::class;

    public function getTitle(): string|Htmlable
    {
        return $this->getRecord()->order_number;
    }

    public function getSubheading(): string
    {
        $order = $this->getRecord();

        return sprintf('Total %s  ·  Paid %s  ·  Balance due %s  ·  Fiscal receipt # %s', Money::format($order->total, 2), Money::format($order->paid_amount, 2), Money::format($order->balance, 2), $order->fiscal_receipt_number ?? '—');
    }

    protected function getHeaderActions(): array
    {
        return [
            SalesOrderActions::make(),
        ];
    }
}
