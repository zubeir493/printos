<x-filament-widgets::widget>
    <section class="overview-card">
        <div class="overview-heading">
            <h2>Production deadlines</h2>
            <a href="{{ $url }}" wire:navigate>All jobs <x-heroicon-m-arrow-up-right /></a>
        </div>
        <div class="overview-summary">
            <strong>{{ number_format($total) }}</strong>
            <span>Past due or due in the next 7 days</span>
        </div>
        @forelse ($jobs as $job)
            @php
                $deadline = $job->production_due_date ?? $job->submission_date;
                $late = $deadline->isBefore(today());
            @endphp
            <a href="{{ App\Filament\Resources\JobOrders\JobOrderResource::getUrl('view', ['record' => $job]) }}" wire:navigate class="overview-row">
                <span class="overview-record">
                    <b>{{ $job->name }}</b>
                    <small>{{ $job->job_order_number }} · {{ ucfirst((string) $job->status) }}</small>
                </span>
                <span @class(['overview-pill', 'is-late' => $late, 'is-today' => $deadline->isToday()])>
                    {{ $late ? (int) $deadline->diffInDays(today()).'d late' : ($deadline->isToday() ? 'Today' : $deadline->format('M j')) }}
                </span>
            </a>
        @empty
            <p class="overview-empty"><x-heroicon-o-check-circle />No production deadlines in this window.</p>
        @endforelse
    </section>
</x-filament-widgets::widget>
