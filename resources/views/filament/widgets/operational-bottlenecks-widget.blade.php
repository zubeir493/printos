<x-filament-widgets::widget>
    <section class="overview-card">
        <div class="overview-heading">
            <h2>Work queues</h2>
        </div>
        @foreach ($rows as $row)
            <a class="overview-row" wire:navigate href="{{ $row->url }}">
                <x-filament::icon :icon="$row->icon" class="queue-icon" />
                <span class="grow">{{ $row->label }}</span>
                <b>{{ number_format($row->value) }}</b>
                <x-heroicon-m-chevron-right class="size-4 text-gray-400" />
            </a>
        @endforeach
    </section>
</x-filament-widgets::widget>
