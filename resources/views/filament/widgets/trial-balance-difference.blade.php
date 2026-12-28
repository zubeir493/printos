<div class="rounded-xl border border-gray-200 bg-white p-4 shadow-sm dark:border-gray-700 dark:bg-gray-900">
    <div class="flex items-center justify-between gap-3">
        <div>
            <div class="text-xs font-medium text-gray-500 dark:text-gray-400">Trial Balance Difference</div>
            <div class="mt-1 text-lg font-semibold tabular-nums {{ $isBalanced ? 'text-success-600 dark:text-success-400' : 'text-danger-600 dark:text-danger-400' }}">
                {{ \App\Support\Money::format($difference, 2) }}
            </div>
        </div>
        <x-filament::badge :color="$isBalanced ? 'success' : 'danger'">
            {{ $isBalanced ? 'Balanced' : 'Out of Balance' }}
        </x-filament::badge>
    </div>
</div>
