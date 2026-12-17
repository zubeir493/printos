<?php

namespace App\Services\Dielines\Templates;

class PizzaSliceBoxTemplate extends PolygonPizzaBoxTemplate
{
    public function key(): string
    {
        return 'pizza-slice-box';
    }

    public function name(): string
    {
        return 'Pizza Slice Box';
    }

    public function description(): string
    {
        return 'A triangular pizza carton with a side-hinged lid, curved locking slit and rounded wall ends.';
    }

    public function referenceUrl(): ?string
    {
        return 'https://www.pacdora.com/dielines-detail/custom-dimensions-triangle-pizza-box-dieline-180083';
    }

    public function baseDimensionLabels(): array
    {
        return ['l' => 'Crust edge width', 'w' => 'Sloping side length', 'h' => 'Wall height'];
    }

    public function defaults(): array
    {
        return ['l' => 80, 'w' => 120, 'h' => 20, 'side_tuck' => 13];
    }

    public function advancedFields(): array
    {
        return [
            ['key' => 'side_tuck', 'label' => 'Side tuck depth', 'default' => 13, 'min' => 1, 'suffix' => 'mm'],
        ];
    }

    public function dimensionRules(array $dimensions): array
    {
        $v = $this->dimensionsForRules($dimensions);

        return [...parent::dimensionRules($dimensions), 'w' => ['min:'.$v['l']]];
    }

    public function generate(array $dimensions): array
    {
        ['l' => $l, 'w' => $w, 'h' => $h, 'side_tuck' => $tuck] = [...$this->defaults(), ...$dimensions];
        $sin = $l / (2 * $w);
        $cos = sqrt(1 - $sin ** 2);
        $lidWidth = $l - .5;
        $hinge = $w - .5;
        $along = $lidWidth ** 2 / (2 * $hinge);
        $across = sqrt($lidWidth ** 2 - $along ** 2);
        $centre = $l / 2 - (.5 + $along) * $sin + ($h + $across) * $cos;
        $crown = $l * .275;
        $rim = $crown + $h + .5;

        // Distances along each sloping side and perpendicular to it keep the two wall strips parallel.
        $side = fn (int $sign, float $distance, float $offset): array => [
            $centre + $sign * ($l / 2 - $distance * $sin + $offset * $cos),
            $rim + $distance * $cos + $offset * $sin,
        ];
        $left = $side(-1, 0, 0);
        $right = $side(1, 0, 0);
        $topLeft = [$left[0], $crown];
        $topRight = [$right[0], $crown];
        $tip = $side(1, $w, 0);
        $insideLeft = $side(-1, .5, 0);
        $insideRight = $side(1, .5, 0);
        $outsideLeft = $side(-1, .5, $h);
        $outsideRight = $side(1, .5, $h);
        $lidTip = $side(-1, $w, $h);
        $lidCorner = $side(-1, .5 + $along, $h + $across);
        $wallTip = $side(1, $w, $h);

        $dx = ($lidCorner[0] - $outsideLeft[0]) / $lidWidth;
        $dy = ($lidCorner[1] - $outsideLeft[1]) / $lidWidth;
        $slot = fn (float $distance): array => [
            $outsideLeft[0] + $distance * $dx + .8 * $h * $dy,
            $outsideLeft[1] + $distance * $dy - .8 * $h * $dx,
        ];
        $margin = min($lidWidth / 3, $tuck * 1.25);
        $cut = [
            ...$this->circularCut($topLeft, $topRight, $crown),
            ...$this->precisionPolyline([$topRight, $right, $insideRight]),
            ...$this->circularCut($insideRight, $outsideRight, $h / 2),
            ...$this->precisionPolyline([
                $outsideRight, $side(1, .5 + $tuck, $h + $tuck),
                $side(1, $w - $tuck - 3.05366303495566, $h + $tuck), $wallTip, $tip,
            ]),
            ...$this->circularCut($tip, $lidTip, $h / 2),
            ...$this->precisionPolyline([$lidTip, $lidCorner]),
            ...$this->circularCut($lidCorner, $outsideLeft, -$h * $cos / 2),
            ...$this->circularCut($outsideLeft, $insideLeft, $h / 2),
            ...$this->precisionPolyline([$insideLeft, $left, $topLeft]),
            ...$this->circularCut($slot($margin), $slot($lidWidth - $margin), 2),
        ];
        $crease = [
            ...$this->precisionPolyline([$topLeft, $topRight]),
            ...$this->precisionPolyline([$right, $left]),
            ...$this->precisionPolyline([$outsideLeft, $insideLeft, $tip, $lidTip, $outsideLeft]),
            ...$this->precisionPolyline([$outsideRight, $wallTip]),
            ...$this->precisionPolyline([$tip, $insideRight, $outsideRight]),
        ];

        return $this->panelGeometry([['cut' => $cut, 'crease' => $crease]], [
            $this->label($centre, $rim + $w * $cos / 3, 'Base'),
            $this->label(($lidCorner[0] + $outsideLeft[0] + $lidTip[0]) / 3, ($lidCorner[1] + $outsideLeft[1] + $lidTip[1]) / 3, 'Lid'),
        ]);
    }

    /**
     * @param  array{float, float}  $from
     * @param  array{float, float}  $to
     * @return array<int, array{x1: float, y1: float, x2: float, y2: float}>
     */
    private function circularCut(array $from, array $to, float $rise): array
    {
        $dx = $to[0] - $from[0];
        $dy = $to[1] - $from[1];
        $chord = hypot($dx, $dy);
        $radius = ($chord ** 2 / 4 + $rise ** 2) / (2 * $rise);
        $cx = ($from[0] + $to[0]) / 2 - ($radius - $rise) * $dy / $chord;
        $cy = ($from[1] + $to[1]) / 2 + ($radius - $rise) * $dx / $chord;
        $start = atan2($from[1] - $cy, $from[0] - $cx);

        return $this->precisionArc($cx, $cy, abs($radius), $start, $start + 4 * atan(2 * $rise / $chord), .002);
    }
}
