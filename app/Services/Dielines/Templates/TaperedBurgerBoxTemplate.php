<?php

namespace App\Services\Dielines\Templates;

use App\Services\Dielines\Concerns\BuildsReferencedDielines;
use App\Services\Dielines\DielineTemplateContract;
use App\Services\Dielines\Geometry\PanelProfile;

class TaperedBurgerBoxTemplate implements DielineTemplateContract
{
    use BuildsReferencedDielines;

    public function key(): string
    {
        return 'tapered-burger-box';
    }

    public function name(): string
    {
        return 'Tapered Locking Burger Box';
    }

    public function description(): string
    {
        return 'A tapered burger tray with folding corner gussets and a hinged lid that closes with a rounded tongue in the front flap.';
    }

    public function referenceUrl(): ?string
    {
        return 'https://www.diecuttemplates.com/dielines/69005/food-boxes-becf-12017';
    }

    public function referenceDrawingUrl(): ?string
    {
        return $this->referenceUrl().'#svg';
    }

    public function defaults(): array
    {
        return ['l' => 150, 'w' => 100, 'h' => 50, 'wall_taper' => 10, 'lock_tongue' => 30];
    }

    public function advancedFields(): array
    {
        return [
            ['key' => 'wall_taper', 'label' => 'Wall flare per side', 'default' => 10, 'min' => 1, 'suffix' => 'mm'],
            ['key' => 'lock_tongue', 'label' => 'Lock tongue width', 'default' => 30, 'min' => 1, 'suffix' => 'mm'],
        ];
    }

    public function dimensionRules(array $dimensions): array
    {
        $v = $this->dimensionsForRules($dimensions);

        return [
            'wall_taper' => ['max:'.($v['h'] / 2)],
            'lock_tongue' => ['max:'.($v['l'] / 2)],
        ];
    }

    public function generate(array $dimensions): array
    {
        ['l' => $l, 'w' => $w, 'h' => $h, 'wall_taper' => $flare, 'lock_tongue' => $tongue] = [...$this->defaults(), ...$dimensions];
        $columns = [
            [-80, -$h - .3 * $w], [-50, -$h], [-10, -$flare], [0, 0],
            [52, $l / 2 - 23 * $tongue / 30], [90, $l / 2 + $tongue / 2],
            [150, $l], [160, $l + $flare], [200, $l + $h], [230, $l + $h + .3 * $w],
        ];
        $front = $h + .5 + .6 * $w;
        $rows = [
            [-239, -$w - $h - .5 - .885 * $w], [-150.5, -$w - $h - .5], [-150, -$w - $h],
            [-110, -$w - $flare], [-100, -$w], [0, 0], [10, $flare], [50, $h], [50.5, $h + .5],
            [110.5, $front], [128.5, $front + .6 * $tongue],
        ];
        // Project the gusset endpoints together so the diagonal scores remain straight.
        $layers = (new PanelProfile)->project($this->key(), fn (float $x, float $y): array => [
            PanelProfile::station($x, $columns), PanelProfile::station($y, $rows),
        ]);

        return $this->panelGeometry([$layers], [$this->label($l / 2, -$w / 2, 'Base')]);
    }
}
