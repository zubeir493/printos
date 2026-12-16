<x-filament-widgets::widget>
    <section class="overview-card">
        <div class="overview-heading">
            <h2>Overdue collections</h2>
            <a href="{{ $url }}" wire:navigate>All invoices <x-heroicon-m-arrow-up-right /></a>
        </div>
        <div class="overview-summary">
            <strong>{{ number_format($balance, 2) }} <span class="overview-unit">{{ $currency }}</span></strong>
            <span>Customer balances · Largest first</span>
        </div>
        @forelse ($invoices as $invoice)
            <a href="{{ App\Filament\Resources\Invoices\InvoiceResource::getUrl('view', ['record' => $invoice]) }}" wire:navigate class="overview-row">
                <span class="overview-record">
                    <b>{{ $invoice->partner?->name ?? 'Unassigned customer' }}</b>
                    <small>{{ $invoice->invoice_number }} · {{ (int) $invoice->due_date->diffInDays(today()) }}d late</small>
                </span>
                <b>{{ number_format($invoice->balance_due, 2) }}</b>
            </a>
        @empty
            <p class="overview-empty"><x-heroicon-o-check-circle />No overdue customer invoices.</p>
        @endforelse
    </section>
</x-filament-widgets::widget>
