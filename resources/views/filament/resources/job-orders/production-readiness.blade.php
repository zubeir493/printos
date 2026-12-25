<div class="space-y-3 text-sm" role="status" aria-live="polite">
    <div class="space-y-2">
        <h3 class="font-semibold text-gray-950 dark:text-white">Materials</h3>
        @if (! $warehouseVisible)
            <p class="text-gray-500 dark:text-gray-400">Availability requires warehouse access.</p>
        @elseif ($materials)
            @foreach ($materials as $line)
                <div class="space-y-1 border-b border-gray-200 pb-2 last:border-0 dark:border-white/10">
                    <div class="flex items-start justify-between gap-2">
                        <p class="font-medium">{{ $line['material_name'] }}</p>
                        @if ($line['shortage'] > 0)
                            <span class="shrink-0 text-xs font-medium text-warning-600 dark:text-warning-400"><span class="sr-only">Shortage </span>{{ Number::format($line['shortage'], maxPrecision: 4) }} short</span>
                        @endif
                    </div>
                    <dl class="flex flex-wrap gap-x-3 gap-y-1 text-xs text-gray-600 dark:text-gray-400">
                        <div class="flex gap-1"><dt>Required</dt><dd class="font-medium tabular-nums">{{ Number::format($line['required'], maxPrecision: 4) }} {{ in_array(strtolower($line['unit']), ['sheet', 'sheets']) ? 'parent sheets' : $line['unit'] }}</dd></div>
                        <div class="flex gap-1"><dt>Available</dt><dd>{{ Number::format($line['available'], maxPrecision: 4) }}</dd></div>
                        @if ($line['reserved'] > 0)
                            <div class="flex gap-1"><dt>Reserve quantity</dt><dd>{{ Number::format($line['reserved'], maxPrecision: 4) }}</dd></div>
                        @endif
                        @if ($line['issued'] > 0)
                            <div class="flex gap-1"><dt>Issued</dt><dd>{{ Number::format($line['issued'], maxPrecision: 4) }}</dd></div>
                        @endif
                    </dl>
                </div>
            @endforeach
        @else
            @if ($boardName)<p class="font-medium">{{ $boardName }}</p>@endif
            <p class="text-gray-500 dark:text-gray-400">{{ $layoutPending ? 'Confirm the sheet layout to calculate requirements.' : 'Add material requirements when known.' }}</p>
        @endif
        @if ($materialsConflict)
            <p class="text-warning-600 dark:text-warning-400">Review historical material quantities before replacing them with calculated requirements.</p>
        @endif
    </div>
    @if ($files)
        <div class="space-y-2 border-t border-gray-200 pt-3 dark:border-white/10">
            <h3 class="font-semibold text-gray-950 dark:text-white">Prepress</h3>
            @foreach ($files as $file)
                <div class="flex items-start justify-between gap-2 text-xs">
                    <span>{{ $file['label'] }}</span>
                    <span @class(['text-success-600 dark:text-success-400' => $file['ready'], 'text-warning-600 dark:text-warning-400' => ! $file['ready']])>{{ $file['state'] }}</span>
                </div>
            @endforeach
        </div>
    @endif
    @if ($route || $routePending)
        <div class="space-y-2 border-t border-gray-200 pt-3 dark:border-white/10">
            <h3 class="font-semibold text-gray-950 dark:text-white">Production route</h3>
            @foreach ($route as $operation)
                <p class="text-xs">{{ $operation }}</p>
            @endforeach
            @if ($routePending)
                <p class="text-warning-600 dark:text-warning-400 text-xs">Confirm the production setup with estimating.</p>
            @endif
        </div>
    @endif
    @if ($commercial !== null)
        <div class="space-y-1 border-t border-gray-200 pt-3 dark:border-white/10">
            <h3 class="font-semibold text-gray-950 dark:text-white">Commercial approval</h3>
            <p @class(['text-xs', 'text-success-600 dark:text-success-400' => $commercialReady, 'text-warning-600 dark:text-warning-400' => ! $commercialReady])>{{ $commercial }}</p>
        </div>
    @endif
    @if (! $released)
        <div class="space-y-1 border-t border-gray-200 pt-3 dark:border-white/10">
            <h3 class="font-semibold text-gray-950 dark:text-white">Production release</h3>
            @if ($issues)
                <p class="text-xs font-medium text-danger-600 dark:text-danger-400">Release blocked · {{ count($issues) }} {{ count($issues) === 1 ? 'requirement' : 'requirements' }} pending</p>
                <ul class="list-disc space-y-1 pl-4 text-xs text-gray-600 dark:text-gray-400">
                    @foreach ($additionalIssues as $issue)<li>{{ $issue }}</li>@endforeach
                </ul>
            @else
                <p class="text-xs font-medium text-success-600 dark:text-success-400">Ready for production</p>
            @endif
        </div>
    @endif
</div>
