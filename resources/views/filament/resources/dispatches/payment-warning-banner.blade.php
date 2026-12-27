@if ($gate)
    <div
        role="alert"
        class="rounded-lg border border-danger-300 bg-danger-50 px-4 py-3 text-sm text-danger-950 dark:border-danger-500/40 dark:bg-danger-950/30 dark:text-danger-100"
    >
        <div class="font-semibold">
            {{ $gate['is_authorized'] ? 'Unpaid Balance Warning' : 'Dispatch Hold' }}
        </div>
        <p class="mt-0.5 text-xs">{{ $gate['message'] }}</p>
    </div>
@endif
