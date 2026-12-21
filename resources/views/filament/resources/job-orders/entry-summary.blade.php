@php
    $currency = \App\Support\Money::currencyCode();
    $format = fn ($value, $precision = 2) => \App\Support\Money::format($value, $precision, $currency);
@endphp

<div class="job-entry-summary" role="status" aria-live="polite">
    @if ($showPrice)
        <dl class="job-entry-amounts">
            <div><dt>Unit price</dt><dd>{{ $price ? $format($price['subtotal'] / $quantity, 4) : '—' }}</dd></div>
            <div><dt>Subtotal</dt><dd>{{ $price ? $format($price['subtotal']) : '—' }}</dd></div>
            <div><dt>Tax (VAT)</dt><dd>{{ $price ? $format($price['tax_amount']) : '—' }}</dd></div>
            <div class="job-entry-total"><dt>Total</dt><dd>{{ $price ? $format($price['total']) : 'Price pending' }}</dd></div>
        </dl>
        @if (! $price)
            <p class="job-entry-pricing-note">
                @if ($hasPreview)
                    Automatic pricing needs a verified production setup. {{ $canReview ? 'Use Review estimate or enter an agreed unit price.' : 'Ask estimating to complete the setup.' }}
                @else
                    Enter an agreed price or select a finalized estimate in Optional details.
                @endif
            </p>
        @endif
        @if ($belowCost)
            <p class="text-danger-700 dark:text-danger-400">Below cost · Finance review required</p>
        @endif
    @endif

    @if ($hasPreview)
        @if ($incomplete && $diagnostics)
            <details class="job-entry-diagnostics">
                <summary>{{ $price ? 'Costing still incomplete' : 'Missing costing inputs' }} ({{ count($diagnostics) }})</summary>
                <ul>
                    @foreach ($diagnostics as $diagnostic)
                        <li>{{ $diagnostic }}</li>
                    @endforeach
                </ul>
            </details>
        @endif
        <div class="job-entry-requirement">
            <x-heroicon-o-rectangle-stack class="size-5" />
            <div>
                <strong>Paper</strong>
                @if ($paper)
                    <p>{{ $paper['required'] }}</p>
                    <p>{{ $paper['available'] }}
                        @if ($paper['short'])
                            · <span class="font-semibold text-amber-800 dark:text-amber-300">{{ $paper['short'] }}</span>
                        @endif
                    </p>

                @else
                    <p>Layout pending · Confirm the board and flat blank with estimating.</p>
                @endif
            </div>
        </div>
        <div class="job-entry-requirement">
            <x-heroicon-o-paper-clip class="size-5" />
            <div>
                <strong>Files needed</strong>
                <p>{{ implode(', ', $files) ?: 'None' }}</p>
                @if ($revised)
                    <p>Review proof, inks and plates</p>
                @endif
            </div>
        </div>
    @else
        <p>Review materials and files after saving.</p>
    @endif
</div>
