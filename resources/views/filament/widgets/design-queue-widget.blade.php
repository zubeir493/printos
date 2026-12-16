<x-filament-widgets::widget>
    <section class="overview-card">
        <div class="overview-heading">
            <h2>Proof queue</h2>
            <a href="{{ $url }}" wire:navigate>All in design <x-heroicon-m-arrow-up-right /></a>
        </div>
        @forelse ($jobs as $job)
            @php
                $date = $job->proof_due_date;
                $late = $date?->isBefore(today());
            @endphp
            <a href="{{ App\Filament\Resources\JobOrders\JobOrderResource::getUrl('view', ['record' => $job]) }}" wire:navigate class="overview-row">
                <span class="overview-record">
                    <b>{{ $job->name }}</b>
                    <small>{{ $job->job_order_number }} · {{ $job->uploads_count === 0 ? 'No upload' : ($job->pending_count ? 'Awaiting review' : 'Files approved') }}</small>
                </span>
                <span @class(['overview-pill', 'is-late' => $late, 'is-today' => $date?->isToday()])>
                    {{ $late ? (int) $date->diffInDays(today()).'d late' : ($date?->isToday() ? 'Today' : ($date?->format('M j') ?? 'No proof date')) }}
                </span>
            </a>
        @empty
            <p class="overview-empty"><x-heroicon-o-check-circle />No jobs waiting for design.</p>
        @endforelse
    </section>
</x-filament-widgets::widget>
