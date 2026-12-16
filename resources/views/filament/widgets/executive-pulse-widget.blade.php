<x-filament-widgets::widget class="dashboard-wide">
    <section class="overview-card cash-flow" x-data="{ metric: 'in' }" aria-label="Cash flow">
        <div class="overview-heading">
            <h2>Cash flow <span class="overview-unit">{{ $currency }}</span></h2>
            <div class="period-picker" role="group" aria-label="Reporting period">
                @foreach ($this::PERIODS as $period)
                    <button type="button" wire:click="changePeriod({{ $period }})" wire:loading.attr="disabled"
                        aria-pressed="{{ $days === $period ? 'true' : 'false' }}">{{ $period }} days</button>
                @endforeach
            </div>
        </div>
        <div wire:loading.class="opacity-60" wire:key="cash-{{ $days }}">
            <div class="cash-metrics" role="group" aria-label="Chart metric">
                @foreach ($metrics as $key => $item)
                    <button type="button" x-on:click="metric = '{{ $key }}'" x-bind:aria-pressed="metric === '{{ $key }}'">
                        <span>{{ $item['label'] }}</span>
                        <span class="cash-value">
                            <strong title="{{ number_format($item['total'], 2) }} {{ $currency }}">{{ abs($item['total']) >= 1000000 ? Illuminate\Support\Number::abbreviate($item['total'], 2) : number_format($item['total'], 2) }}</strong>
                            @if ($item['change'] !== null)
                                <span @class(['overview-pill', 'is-positive' => $item['change'] > 0 && $key !== 'out', 'is-late' => $item['change'] < 0 && $key !== 'out'])>
                                    {{ $item['change'] > 0 ? '+' : '' }}{{ number_format($item['change'], 1) }}%
                                </span>
                            @endif
                        </span>
                        <span class="cash-prior">Previous {{ number_format($item['prior'], 2) }}</span>
                    </button>
                @endforeach
            </div>
            @if ($hasPayments)
                @foreach ($metrics as $key => $item)
                    @php
                        $top = $item['ticks'][0];
                        $range = $top - min($item['ticks']);
                        $zero = 160 * $top / $range;
                    @endphp
                    <div x-cloak x-show="metric === '{{ $key }}'" class="cash-plot"
                        x-data="{ index: null, values: @js($item['values']), dates: @js($dates), format(value) { return value.toLocaleString('en-US', { minimumFractionDigits: 2, maximumFractionDigits: 2 }) } }">
                        <div class="cash-axis" aria-hidden="true">
                            @foreach ($item['ticks'] as $tick)
                                <span>{{ Illuminate\Support\Number::abbreviate($tick, maxPrecision: 2) }}</span>
                            @endforeach
                        </div>
                        <div class="cash-graph" role="slider" tabindex="0"
                            aria-label="Daily {{ strtolower($item['label']) }} in {{ $currency }}"
                            aria-valuemin="0" aria-valuemax="{{ $days - 1 }}"
                            x-bind:aria-valuenow="index ?? {{ $days - 1 }}"
                            x-bind:aria-valuetext="dates[1][index ?? {{ $days - 1 }}] + ' ' + format(values[1][index ?? {{ $days - 1 }}]) + ', previous ' + format(values[0][index ?? {{ $days - 1 }}])"
                            x-on:focus="index ??= {{ $days - 1 }}" x-on:blur="index = null"
                            x-on:keydown.left.prevent="index = Math.max(0, (index ?? {{ $days - 1 }}) - 1)"
                            x-on:keydown.right.prevent="index = Math.min({{ $days - 1 }}, (index ?? {{ $days - 1 }}) + 1)"
                            x-on:keydown.home.prevent="index = 0" x-on:keydown.end.prevent="index = {{ $days - 1 }}"
                            x-on:keydown.escape="index = null" x-on:pointerleave="if ($event.pointerType === 'mouse') index = null"
                            x-on:pointerdown="index = Math.round($event.offsetX / $el.clientWidth * {{ $days - 1 }})"
                            x-on:pointermove="index = Math.max(0, Math.min({{ $days - 1 }}, Math.round($event.offsetX / $el.clientWidth * {{ $days - 1 }})))">
                            <svg viewBox="0 0 1000 160" preserveAspectRatio="none" aria-hidden="true">
                                <defs>
                                    <linearGradient id="fill-{{ $this->getId() }}-{{ $key }}" x1="0" y1="0" x2="0" y2="1">
                                        <stop stop-color="currentColor" stop-opacity=".16"/>
                                        <stop offset="1" stop-color="currentColor" stop-opacity=".01"/>
                                    </linearGradient>
                                </defs>
                                @foreach ($item['ticks'] as $tick)
                                    <line x1="0" x2="1000" y1="{{ $loop->index * 160 / ($loop->count - 1) }}" y2="{{ $loop->index * 160 / ($loop->count - 1) }}" stroke="{{ $tick == 0 ? 'var(--gray-300)' : 'var(--gray-200)' }}" vector-effect="non-scaling-stroke"/>
                                @endforeach
                                <polygon points="0,{{ $zero }} {{ $item['points'][1] }} 1000,{{ $zero }}" fill="url(#fill-{{ $this->getId() }}-{{ $key }})"/>
                                <polyline points="{{ $item['points'][0] }}" stroke="var(--gray-400)" stroke-dasharray="4 5" stroke-width="1.75" fill="none" vector-effect="non-scaling-stroke"/>
                                <polyline points="{{ $item['points'][1] }}" stroke="currentColor" stroke-linejoin="round" stroke-width="2.5" fill="none" vector-effect="non-scaling-stroke"/>
                            </svg>
                            <div class="cash-marker" x-show="index !== null" x-bind:style="{
                                left: (index * 100 / {{ $days - 1 }}) + '%',
                                '--point-height': ({{ $top }} - (values[1][index] ?? 0)) * 100 / {{ $range }} + '%'
                            }">
                                <div class="cash-tip" x-bind:class="{ 'from-end': index >= {{ $days / 2 }} }">
                                    <template x-for="p in [1, 0]">
                                        <div><span x-text="dates[p][index]"></span><b x-text="format(values[p][index] ?? 0)"></b></div>
                                    </template>
                                </div>
                            </div>
                        </div>
                        <div class="cash-dates" aria-hidden="true">
                            @foreach ($dates[1] as $date)
                                @if (in_array($loop->index, [0, round(($days - 1) / 4), round(($days - 1) / 2), round(3 * ($days - 1) / 4), $days - 1]))
                                    <span style="left: {{ $loop->index * 100 / ($days - 1) }}%">{{ $date }}</span>
                                @endif
                            @endforeach
                        </div>
                    </div>
                @endforeach
                <div class="cash-legend">
                    <span>{{ $dates[1][0] }} – {{ $dates[1][$days - 1] }}</span>
                    <span>{{ $dates[0][0] }} – {{ $dates[0][$days - 1] }}</span>
                </div>
            @else
                <p class="overview-empty">No payments recorded in either period.</p>
            @endif
        </div>
    </section>
</x-filament-widgets::widget>
