<x-filament-widgets::widget>
    <section class="overview-card">
        <div class="overview-heading">
            <h2>Overdue collections</h2>
            <a href="{{ $url }}" wire:navigate>All orders <x-heroicon-m-arrow-up-right /></a>
        </div>
        <div class="overview-summary">
            <strong>{{ number_format($balance, 2) }} <span class="overview-unit">{{ $currency }}</span></strong>
            <span>Customer balances · Largest first</span>
        </div>
        @forelse ($orders as $order)
            <a href="{{ App\Filament\Resources\SalesOrders\SalesOrderResource::getUrl('view', ['record' => $order]) }}" wire:navigate class="overview-row">
                <span class="overview-record">
                    <b>{{ $order->partner?->name ?? 'Unassigned customer' }}</b>
                    <small>{{ $order->order_number }} · {{ (int) $order->due_date->diffInDays(today()) }}d late</small>
                </span>
                <b>{{ number_format($order->outstanding, 2) }}</b>
            </a>
        @empty
            <p class="overview-empty"><x-heroicon-o-check-circle />No overdue customer orders.</p>
        @endforelse
    </section>
</x-filament-widgets::widget>
