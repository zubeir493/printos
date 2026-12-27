<?php

namespace App\Support;

use App\Filament\Support\PanelAccess;
use App\Models\JobOrder;
use App\Models\SalesOrder;

class DispatchPaymentGate
{
    /**
     * @return array{
     *     payment_status: string,
     *     is_authorized: bool,
     *     order_number: string,
     *     balance: float|null,
     *     message: string,
     * }|null
     */
    public static function forJobOrder(?JobOrder $jobOrder): ?array
    {
        if (! $jobOrder || ! $jobOrder->sales_order_id) {
            return null;
        }

        $order = SalesOrder::query()
            ->whereKey($jobOrder->sales_order_id)
            ->first(['id', 'order_number', 'payment_status', 'total']);

        if (! $order || $order->payment_status === 'paid') {
            return null;
        }

        $authorized = PanelAccess::canSeeMoneyValues();
        $balance = $authorized ? max(0.0, round((float) $order->balance, 2)) : null;

        $message = $authorized
            ? sprintf(
                'Unpaid order %s (%s) — Balance due: %s. Confirm finance clearance before releasing goods.',
                $order->order_number,
                ucfirst((string) $order->payment_status),
                Money::format($balance, 2),
            )
            : 'Finance clearance required before releasing goods.';

        return [
            'payment_status' => (string) $order->payment_status,
            'is_authorized' => $authorized,
            'order_number' => (string) $order->order_number,
            'balance' => $balance,
            'message' => $message,
        ];
    }
}
