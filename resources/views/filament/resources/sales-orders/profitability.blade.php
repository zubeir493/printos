@if ($profitability)
    @php
        $money = fn (?float $amount): string => $amount !== null ? \App\Support\Money::format($amount, 2) : '— (Direct Order)';
        $variance = $profitability['variance_vs_estimate'];
        $margin = $profitability['actual_gross_margin'];
    @endphp
    <div class="space-y-4">
        <div class="grid grid-cols-1 gap-3 sm:grid-cols-2 xl:grid-cols-5">
            <div class="rounded-lg border border-gray-200 p-3 dark:border-gray-700">
                <div class="text-xs font-medium text-gray-500 dark:text-gray-400">Agreed Revenue (pre-VAT)</div>
                <div class="mt-1 text-base font-bold tabular-nums text-gray-900 dark:text-gray-100">
                    {{ \App\Support\Money::format($profitability['agreed_revenue'], 2) }}
                </div>
            </div>

            <div class="rounded-lg border border-gray-200 p-3 dark:border-gray-700">
                <div class="text-xs font-medium text-gray-500 dark:text-gray-400">Estimated Cost</div>
                <div class="mt-1 text-base font-bold tabular-nums text-gray-900 dark:text-gray-100">
                    {{ $money($profitability['estimated_cost']) }}
                </div>
            </div>

            <div class="rounded-lg border border-gray-200 p-3 dark:border-gray-700">
                <div class="text-xs font-medium text-gray-500 dark:text-gray-400">Actual Cost</div>
                <div class="mt-1 text-base font-bold tabular-nums text-gray-900 dark:text-gray-100">
                    {{ \App\Support\Money::format($profitability['actual_cost'], 2) }}
                </div>
                <div class="mt-0.5 text-[11px] tabular-nums text-gray-500 dark:text-gray-400">
                    Mat: {{ number_format($profitability['actual_material_cost'], 2) }}
                    · Mach: {{ number_format($profitability['actual_machine_cost'], 2) }}
                    @if ($profitability['actual_extra_cost'] > 0)
                        · Extra: {{ number_format($profitability['actual_extra_cost'], 2) }}
                    @endif
                </div>
            </div>

            <div class="rounded-lg border border-gray-200 p-3 dark:border-gray-700">
                <div class="text-xs font-medium text-gray-500 dark:text-gray-400">Actual Gross Margin</div>
                <div class="mt-1 text-base font-bold tabular-nums {{ $margin >= 0 ? 'text-success-600 dark:text-success-400' : 'text-danger-600 dark:text-danger-400' }}">
                    {{ \App\Support\Money::format($margin, 2) }}
                </div>
                <div class="mt-0.5 text-xs tabular-nums text-gray-600 dark:text-gray-400">
                    {{ number_format($profitability['actual_gross_margin_percent'], 1) }}%
                </div>
            </div>

            <div class="rounded-lg border border-gray-200 p-3 dark:border-gray-700">
                <div class="text-xs font-medium text-gray-500 dark:text-gray-400">Variance vs. Estimate</div>
                <div class="mt-1 text-base font-bold tabular-nums {{ $variance === null ? 'text-gray-500' : ($variance > 0 ? 'text-danger-600 dark:text-danger-400' : 'text-success-600 dark:text-success-400') }}">
                    @if ($variance === null)
                        — (Direct Order)
                    @else
                        {{ $variance > 0 ? '+' : '' }}{{ \App\Support\Money::format($variance, 2) }}
                    @endif
                </div>
            </div>
        </div>

        @if ($profitability['jobs'] !== [])
            <div class="overflow-x-auto rounded-lg border border-gray-200 dark:border-gray-700">
                <table class="w-full text-left text-xs">
                    <thead class="bg-gray-50 text-gray-600 dark:bg-gray-800 dark:text-gray-300">
                        <tr>
                            <th class="px-3 py-2">Job Ticket</th>
                            <th class="px-3 py-2 text-right">Materials</th>
                            <th class="px-3 py-2 text-right">Machine Time</th>
                            <th class="px-3 py-2 text-right">Extra Waste / Plates</th>
                            <th class="px-3 py-2 text-right">Total Actual</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-gray-200 dark:divide-gray-700">
                        @foreach ($profitability['jobs'] as $job)
                            <tr>
                                <td class="px-3 py-2 font-medium text-gray-900 dark:text-gray-100">{{ $job['job_order_number'] }} · {{ $job['name'] }}</td>
                                <td class="px-3 py-2 text-right tabular-nums">{{ \App\Support\Money::format($job['material_cost'], 2) }}</td>
                                <td class="px-3 py-2 text-right tabular-nums">{{ \App\Support\Money::format($job['machine_cost'], 2) }}</td>
                                <td class="px-3 py-2 text-right tabular-nums">
                                    {{ \App\Support\Money::format($job['extra_cost'], 2) }}
                                    @if ($job['extra_waste_sheets'] > 0 || $job['extra_plates'] > 0)
                                        <span class="block text-[11px] text-gray-500">
                                            {{ number_format($job['extra_waste_sheets'], 0) }} sh · {{ $job['extra_plates'] }} pl
                                        </span>
                                    @endif
                                </td>
                                <td class="px-3 py-2 text-right font-semibold tabular-nums">{{ \App\Support\Money::format($job['total_cost'], 2) }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endif
    </div>
@endif
