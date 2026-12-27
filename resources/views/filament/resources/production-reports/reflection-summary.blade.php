<div class="space-y-4 rounded-xl border border-gray-200 bg-white p-4 dark:border-gray-700 dark:bg-gray-900">
    @php
        $adherence = $summary['adherence'];
        $waste = $summary['waste_summary'];
        $machineRows = $summary['machine_efficiency'];
        $downtimeRows = $summary['downtime_breakdown'];
        $carryOver = $summary['carry_over_items'];
        $formatMinutes = fn (int $minutes): string => \App\Services\Production\ProductionTimeCalculator::formatMinutes($minutes);
    @endphp

    <div class="grid grid-cols-1 gap-3 sm:grid-cols-2 xl:grid-cols-4">
        <div class="rounded-lg border border-gray-200 p-3 dark:border-gray-700">
            <div class="text-xs font-medium text-gray-500 dark:text-gray-400">Plan Adherence</div>
            <div class="mt-1 flex items-baseline justify-between gap-2">
                <span class="text-xl font-bold tabular-nums text-gray-900 dark:text-gray-100">
                    {{ number_format($adherence['adherence_percent'], 1) }}%
                </span>
                <span class="text-xs text-gray-600 dark:text-gray-400">
                    {{ $adherence['completed_items'] }}/{{ $adherence['total_items'] }} items
                </span>
            </div>
        </div>

        <div class="rounded-lg border border-gray-200 p-3 dark:border-gray-700">
            <div class="text-xs font-medium text-gray-500 dark:text-gray-400">Planned vs. Actual Sheets</div>
            <div class="mt-1 text-base font-bold tabular-nums text-gray-900 dark:text-gray-100">
                {{ number_format($adherence['actual_sheets'], 0) }} / {{ number_format($adherence['planned_sheets'], 0) }}
            </div>
            <div class="text-xs tabular-nums {{ $adherence['sheet_variance'] < 0 ? 'text-warning-600 dark:text-warning-400' : 'text-success-600 dark:text-success-400' }}">
                Variance: {{ $adherence['sheet_variance'] > 0 ? '+' : '' }}{{ number_format($adherence['sheet_variance'], 0) }} sheets
            </div>
        </div>

        <div class="rounded-lg border border-gray-200 p-3 dark:border-gray-700">
            <div class="text-xs font-medium text-gray-500 dark:text-gray-400">Waste Variance</div>
            <div class="mt-1 text-base font-bold tabular-nums text-gray-900 dark:text-gray-100">
                {{ number_format($waste['actual_waste'], 0) }} / {{ number_format($waste['planned_waste'], 0) }}
            </div>
            <div class="text-xs tabular-nums {{ $waste['variance'] > 0 ? 'text-danger-600 dark:text-danger-400' : 'text-success-600 dark:text-success-400' }}">
                Variance: {{ $waste['variance'] > 0 ? '+' : '' }}{{ number_format($waste['variance'], 0) }} sheets
            </div>
        </div>

        <div class="rounded-lg border border-gray-200 p-3 dark:border-gray-700">
            <div class="text-xs font-medium text-gray-500 dark:text-gray-400">Carry-Over to Next Week</div>
            <div class="mt-1 flex items-center justify-between gap-2">
                <span class="text-xl font-bold tabular-nums text-gray-900 dark:text-gray-100">{{ count($carryOver) }}</span>
                <x-filament::badge :color="count($carryOver) > 0 ? 'warning' : 'success'" size="sm">
                    {{ count($carryOver) > 0 ? 'Pending Rollover' : 'All Complete' }}
                </x-filament::badge>
            </div>
        </div>
    </div>

    <div class="grid grid-cols-1 gap-4 xl:grid-cols-2">
        <div>
            <h4 class="mb-2 text-xs font-semibold uppercase tracking-wide text-gray-500 dark:text-gray-400">Machine Efficiency &amp; Waste</h4>
            <div class="overflow-x-auto rounded-lg border border-gray-200 dark:border-gray-700">
                <table class="w-full text-left text-xs">
                    <thead class="bg-gray-50 text-gray-600 dark:bg-gray-800 dark:text-gray-300">
                        <tr>
                            <th class="px-3 py-2">Machine</th>
                            <th class="px-3 py-2 text-right">Planned</th>
                            <th class="px-3 py-2 text-right">Actual</th>
                            <th class="px-3 py-2 text-right">Downtime</th>
                            <th class="px-3 py-2 text-right">Waste Var.</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-gray-200 dark:divide-gray-700">
                        @forelse ($machineRows as $row)
                            <tr>
                                <td class="px-3 py-2 font-medium text-gray-900 dark:text-gray-100">{{ $row['machine_name'] }}</td>
                                <td class="px-3 py-2 text-right tabular-nums">{{ number_format($row['planned_hours'], 2) }}h</td>
                                <td class="px-3 py-2 text-right tabular-nums">{{ number_format($row['actual_hours'], 2) }}h</td>
                                <td class="px-3 py-2 text-right tabular-nums {{ $row['downtime_minutes'] > 0 ? 'text-danger-600 dark:text-danger-400' : '' }}">
                                    {{ number_format($row['downtime_hours'], 2) }}h
                                </td>
                                <td class="px-3 py-2 text-right tabular-nums {{ $row['waste_variance'] > 0 ? 'text-danger-600 dark:text-danger-400' : 'text-success-600 dark:text-success-400' }}">
                                    {{ $row['waste_variance'] > 0 ? '+' : '' }}{{ number_format($row['waste_variance'], 0) }}
                                </td>
                            </tr>
                        @empty
                            <tr><td colspan="5" class="px-3 py-3 text-center text-gray-500">No machine data yet.</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        </div>

        <div>
            <h4 class="mb-2 text-xs font-semibold uppercase tracking-wide text-gray-500 dark:text-gray-400">Downtime Breakdown by Reason</h4>
            <div class="space-y-2 rounded-lg border border-gray-200 p-3 dark:border-gray-700">
                @forelse ($downtimeRows as $row)
                    <div>
                        <div class="flex items-center justify-between text-xs">
                            <span class="font-medium text-gray-900 dark:text-gray-100">{{ $row['label'] }}</span>
                            <span class="tabular-nums text-gray-600 dark:text-gray-400">
                                {{ $formatMinutes($row['minutes']) }} ({{ number_format($row['hours'], 2) }}h · {{ number_format($row['percent'], 1) }}%)
                            </span>
                        </div>
                        <div class="mt-1 h-1.5 w-full overflow-hidden rounded-full bg-gray-200 dark:bg-gray-700">
                            <div class="h-full rounded-full bg-danger-500" style="width: {{ min(100, $row['percent']) }}%"></div>
                        </div>
                    </div>
                @empty
                    <p class="text-xs text-gray-500 dark:text-gray-400">No downtime logged this week.</p>
                @endforelse
            </div>
        </div>
    </div>

    @if ($carryOver !== [])
        <div class="rounded-lg border border-warning-200 bg-warning-50 p-3 text-xs text-warning-950 dark:border-warning-500/40 dark:bg-warning-950/30 dark:text-warning-100">
            <div class="font-semibold">Unfinished items flagged for carry-over:</div>
            <ul class="mt-1 space-y-0.5">
                @foreach ($carryOver as $item)
                    <li>
                        {{ $item['job_order_number'] }}@if ($item['component_name']) — {{ $item['component_name'] }}@endif
                        ({{ $item['machine_name'] }}): <strong>{{ number_format($item['remaining_quantity'], 0) }}</strong> remaining
                    </li>
                @endforeach
            </ul>
        </div>
    @endif
</div>
