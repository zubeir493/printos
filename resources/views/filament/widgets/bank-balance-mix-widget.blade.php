<x-filament-widgets::widget>
    <section class="overview-card">
        <div class="overview-heading">
            <h2>Bank balances</h2>
            <a href="{{ $url }}" wire:navigate>All banks <x-heroicon-m-arrow-up-right /></a>
        </div>
        <div class="overview-summary">
            <strong>{{ number_format($balance, 2) }} <span class="overview-unit">{{ $currency }}</span></strong>
            <span>{{ $count }} active {{ Str::plural('account', $count) }}{{ $count > 5 ? ' · Top 5 shown' : '' }}</span>
        </div>
        @forelse ($accounts as $account)
            <div class="bank-row">
                <span>{{ $account->label }}</span>
                <b @class(['text-danger-700' => $account->value < 0])>{{ number_format($account->value, 2) }}</b>
                <div aria-hidden="true">
                    <div @class(['bg-primary-500' => $account->value >= 0, 'bg-danger-500' => $account->value < 0]) style="width: {{ abs($account->value) / $largest * 100 }}%"></div>
                </div>
            </div>
        @empty
            <p class="overview-empty">No active bank accounts.</p>
        @endforelse
    </section>
</x-filament-widgets::widget>
