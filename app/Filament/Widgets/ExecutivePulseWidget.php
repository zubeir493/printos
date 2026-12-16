<?php

namespace App\Filament\Widgets;

use App\Filament\Resources\Payments\PaymentResource;
use App\Filament\Support\PanelAccess;
use App\Models\Payment;
use App\Support\Money;
use App\Support\Permissions;
use Filament\Widgets\Widget;
use Livewire\Attributes\Locked;

class ExecutivePulseWidget extends Widget
{
    protected string $view = 'filament.widgets.executive-pulse-widget';

    protected int|string|array $columnSpan = 'full';

    protected static bool $isLazy = false;

    protected ?string $pollingInterval = null;

    public const PERIODS = [7, 14, 30];

    #[Locked]
    public int $days = 14;

    public static function canView(): bool
    {
        return in_array(static::class, Permissions::dashboardWidgets(), true)
            && PanelAccess::canSeeMoneyValues() && PaymentResource::canViewAny();
    }

    public function changePeriod(int $days): void
    {
        abort_unless(in_array($days, self::PERIODS, true), 422);

        $this->days = $days;
    }

    protected function getViewData(): array
    {
        $today = today()->toImmutable();
        $start = $today->subDays(2 * $this->days - 1);
        $payments = Payment::query()
            ->whereNull('voided_at')
            ->where('payment_date', '>=', $start->toDateString())
            ->where('payment_date', '<', $today->addDay()->toDateString())
            ->selectRaw('DATE(payment_date) as day, direction, SUM(amount - COALESCE(withholding_amount, 0)) as cash')
            ->groupByRaw('DATE(payment_date), direction')
            ->toBase()->get()->groupBy('day');

        $dates = [];
        $series = [];
        for ($date = $start; $date <= $today; $date = $date->addDay()) {
            $cash = $payments->get($date->toDateString())?->pluck('cash', 'direction');
            $in = (float) ($cash['inbound'] ?? 0);
            $out = (float) ($cash['outbound'] ?? 0);
            $dates[] = $date->format('M j');
            $series['in'][] = $in;
            $series['out'][] = $out;
            $series['net'][] = round($in - $out, 2);
        }

        return [
            'currency' => Money::currencyCode(),
            'dates' => array_chunk($dates, $this->days),
            'hasPayments' => $payments->isNotEmpty(),
            'metrics' => [
                'in' => $this->metric('Cash in', $series['in']),
                'out' => $this->metric('Cash out', $series['out']),
                'net' => $this->metric('Net cash flow', $series['net']),
            ],
        ];
    }

    /**
     * @param  list<float>  $values
     * @return array{label: string, total: float, prior: float, change: ?float, ticks: list<float>, points: list<string>, values: list<list<float>>}
     */
    private function metric(string $label, array $values): array
    {
        $periods = array_chunk($values, $this->days);
        $prior = round(array_sum($periods[0]), 2);
        $total = round(array_sum($periods[1]), 2);
        $low = min(0, ...$values);
        $high = max(0, ...$values);
        $step = ($high - $low) / 4 ?: 1;
        $scale = 10 ** floor(log10($step));
        $step = ceil($step / $scale) * $scale;
        $bottom = floor($low / $step) * $step;
        $intervals = max(1, (int) ceil(($high - $bottom) / $step));
        $ticks = [];
        for ($i = $intervals; $i >= 0; $i--) {
            $ticks[] = $bottom + $i * $step;
        }

        $points = [];
        foreach ($periods as $daily) {
            $line = [];
            foreach ($daily as $index => $value) {
                $x = 1000 * $index / ($this->days - 1);
                $y = 160 * ($ticks[0] - $value) / ($intervals * $step);
                $line[] = round($x, 2).','.round($y, 2);
            }
            $points[] = implode(' ', $line);
        }

        return [
            'label' => $label,
            'total' => $total,
            'prior' => $prior,
            'change' => $prior > 0 ? round(($total - $prior) / $prior * 100, 1) : null,
            'ticks' => $ticks,
            'points' => $points,
            'values' => $periods,
        ];
    }
}
