<div class="space-y-3">
    <div class="flex items-center justify-between gap-2">
        <span class="text-sm font-semibold text-gray-900 dark:text-gray-100">Weekly capacity</span>
        <span class="text-xs font-medium text-gray-500 dark:text-gray-400">
            {{ \App\Services\Production\ProductionTimeCalculator::formatMinutes($totalMinutes) }} total
        </span>
    </div>

    @forelse ($summaries as $row)
        @php
            $width = min(100, max(0, $row['percent']));
            $barColor = match (true) {
                $row['is_overbooked'] => 'bg-danger-600 dark:bg-danger-500',
                $row['percent'] >= 85 => 'bg-warning-500 dark:bg-warning-400',
                default => 'bg-primary-600 dark:bg-primary-500',
            };
        @endphp
        <div class="rounded-lg border border-gray-200 p-3 dark:border-gray-700">
            <div class="flex items-start justify-between gap-2">
                <div class="min-w-0">
                    <p class="truncate text-xs font-semibold text-gray-900 dark:text-gray-100">{{ $row['machine_name'] }}</p>
                    <p class="mt-0.5 text-xs tabular-nums text-gray-600 dark:text-gray-400">
                        {{ number_format($row['booked_hours'], 1) }}h / {{ number_format($row['capacity_hours'], 1) }}h ({{ number_format($row['percent'], 1) }}%)
                    </p>
                </div>
                <div class="flex shrink-0 flex-wrap justify-end gap-1">
                    @if ($row['is_overbooked'])
                        <x-filament::badge color="danger" size="sm">Overbooked</x-filament::badge>
                    @endif
                    @if ($row['late_risk_count'] > 0)
                        <x-filament::badge color="warning" size="sm">
                            Late Risk ({{ $row['late_risk_count'] }})
                        </x-filament::badge>
                    @endif
                </div>
            </div>
            <div class="mt-2 h-2 w-full overflow-hidden rounded-full bg-gray-200 dark:bg-gray-700" role="progressbar" aria-valuenow="{{ min(100, (int) round($row['percent'])) }}" aria-valuemin="0" aria-valuemax="100">
                <div class="h-full rounded-full transition-all {{ $barColor }}" style="width: {{ $width }}%"></div>
            </div>
        </div>
    @empty
        <p class="text-xs text-gray-500 dark:text-gray-400">Assign a machine and task to see weekly capacity usage.</p>
    @endforelse

    @if ($showCost && $totalCost > 0)
        <div class="flex items-center justify-between border-t border-gray-200 pt-2 text-xs dark:border-gray-700">
            <span class="text-gray-600 dark:text-gray-400">Planned machine cost</span>
            <strong class="tabular-nums text-gray-900 dark:text-gray-100">{{ \App\Support\Money::format($totalCost, 2) }}</strong>
        </div>
    @endif
</div>
