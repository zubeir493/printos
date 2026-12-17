<?php

namespace App\Services\Dielines\Templates;

use App\Services\Dielines\Geometry\PanelProfile;

class HexagonPizzaBoxTemplate extends PolygonPizzaBoxTemplate
{
    public function key(): string
    {
        return 'hexagon-pizza-box';
    }

    public function name(): string
    {
        return 'Interlocking Octagon Pizza Box';
    }

    public function description(): string
    {
        return 'An octagonal pizza box with locking side wings, a doubled front wall and a rounded central lid tuck.';
    }

    public function referenceUrl(): ?string
    {
        return 'https://www.pacdora.com/dielines-detail/custom-dimensions-pizza-box-octagon-dieline-158081';
    }

    public function defaults(): array
    {
        return ['l' => 300, 'w' => 300, 'h' => 50, 'side_tuck' => 48.5, 'corner_cut' => 87.86796564403573, 'front_tuck' => 48.5];
    }

    public function advancedFields(): array
    {
        return [
            ['key' => 'side_tuck', 'label' => 'Lid side tuck depth', 'default' => 48.5, 'min' => 1, 'suffix' => 'mm'],
            ['key' => 'corner_cut', 'label' => 'Corner inset', 'default' => 87.86796564403573, 'min' => 1, 'suffix' => 'mm'],
            ['key' => 'front_tuck', 'label' => 'Front lid tuck depth', 'default' => 48.5, 'min' => 1, 'suffix' => 'mm'],
        ];
    }

    public function dimensionRules(array $dimensions): array
    {
        $v = $this->dimensionsForRules($dimensions);

        return [
            ...parent::dimensionRules($dimensions),
            'corner_cut' => ['min:6', 'max:'.(min($v['l'], $v['w']) / 3)],
            'front_tuck' => ['min:6', 'max:'.$v['h']],
        ];
    }

    public function generate(array $dimensions): array
    {
        $v = [...$this->defaults(), ...$dimensions];
        ['l' => $l, 'w' => $w, 'h' => $h, 'side_tuck' => $side] = $v;
        [$sourceColumns, $sourceRows] = $this->panelStations($this->defaults());
        [$targetColumns, $targetRows] = $this->panelStations($v);
        $columns = array_map(null, $sourceColumns, $targetColumns);
        $rows = array_map(null, $sourceRows, $targetRows);

        $layers = (new PanelProfile)->project($this->key(), function (float $x, float $y) use ($columns, $rows, $side, $h, $w): array {
            $height = match (true) {
                $x > 550 && $y < 51 => $h + 1 - (51 - $y) * $side / 48.5,
                $x > 550 && $y > 349 => $h + $w - 1 + ($y - 349) * $side / 48.5,
                default => PanelProfile::station($y, $rows),
            };

            return [PanelProfile::station($x, $columns), $height];
        });

        return $this->panelGeometry([$layers], [
            $this->label($targetColumns[4] + $l / 2, $h + $w / 2, 'Base'),
            $this->label($targetColumns[10] + $l / 2, $h + $w / 2, 'Lid'),
        ]);
    }

    /**
     * @param  array<string, float|int>  $dimensions
     * @return array{list<float|int>, list<float|int>}
     */
    private function panelStations(array $dimensions): array
    {
        ['l' => $l, 'w' => $w, 'h' => $h, 'corner_cut' => $corner, 'front_tuck' => $front] = $dimensions;
        $wing = 79 * $h / 50;
        $overhang = 43.44864849528474 * $h / 50;
        $base = $wing + $overhang;
        $hinge = $base + $l;
        $lid = $hinge + $h + 1.5;
        $end = $lid + $l;
        $inset = $corner * tan(deg2rad(24));

        return [
            [
                0, $base - $h - 4, $base - $h, $wing, $base, $base + 4,
                $base + $corner, $hinge - $corner, $hinge, $hinge + $overhang,
                $lid, $lid + $corner, $end - $corner, $end - 5, $end, $end - 5 + $front,
            ],
            [0, $h, $h + 1, $h + $inset, $h + $w - $inset, $h + $w - 1, $h + $w, 2 * $h + $w],
        ];
    }
}
