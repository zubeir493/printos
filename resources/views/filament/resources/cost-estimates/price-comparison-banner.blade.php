@php
    $summary = $this->priceComparison;
@endphp
@if ($summary)
    @php
        $currency = $summary['currency_code'] ?? null;
        $formatPrice = fn (?float $value): string => $value !== null
            ? \App\Support\Money::format($value, $value < 0.01 && $value > 0 ? 6 : 2, $currency)
            : 'N/A';
        $delta = $summary['material_delta_percent'];
        $record = $this->getRecord();
    @endphp
    <div
        role="status"
        class="rounded-lg border border-amber-300 bg-amber-50 px-4 py-3 text-sm text-amber-950 dark:border-amber-500/40 dark:bg-amber-950/30 dark:text-amber-100"
    >
        <div class="font-medium">
            Previous unit price: {{ $formatPrice($summary['previous_unit_price']) }}
            → Current cost-adjusted unit price: {{ $formatPrice($summary['current_unit_price']) }}
            @if ($delta !== null)
                <span class="font-semibold">
                    (Material delta: {{ $delta > 0 ? '+' : '' }}{{ number_format($delta, 1) }}%)
                </span>
            @endif
        </div>
        <div class="mt-1 flex flex-wrap items-center gap-x-3 gap-y-1 text-xs text-amber-800 dark:text-amber-200">
            @if ($summary['previous_job_order_number'] !== '')
                <span>Re-quoting from {{ $summary['previous_job_order_number'] }}</span>
            @endif
            @if ($record?->artwork_id)
                <span>Artwork #{{ $record->artwork_id }} linked</span>
            @endif
            @if ($record?->dieline_id)
                <span>Dieline: {{ $record->dieline?->name ?? '#'.$record->dieline_id }}</span>
            @endif
        </div>
    </div>
@endif
