<?php

namespace App\Services\Dielines\Templates;

use App\Services\Dielines\Concerns\BuildsReferencedDielines;
use App\Services\Dielines\DielineTemplateContract;

class SideLockBurgerBoxTemplate implements DielineTemplateContract
{
    use BuildsReferencedDielines;

    public function key(): string
    {
        return 'side-lock-burger-box';
    }

    public function name(): string
    {
        return 'Side Lock Burger Box';
    }

    public function description(): string
    {
        return 'A glue-free burger carton with four corner ears that engage the sidewall slots and a long front tuck on the hinged lid.';
    }

    public function referenceUrl(): ?string
    {
        return 'https://www.diecuttemplates.com/dielines/10514/food-boxes-becf-12001';
    }

    public function referenceDrawingUrl(): ?string
    {
        return $this->referenceUrl().'#svg';
    }

    public function defaults(): array
    {
        return ['l' => 200, 'w' => 100, 'h' => 40, 'corner_lock' => 20, 'front_tuck' => 17.5];
    }

    public function advancedFields(): array
    {
        return [
            ['key' => 'corner_lock', 'label' => 'Corner locking ear depth', 'default' => 20, 'min' => 1, 'suffix' => 'mm'],
            ['key' => 'front_tuck', 'label' => 'Front lid tuck depth', 'default' => 17.5, 'min' => 1, 'suffix' => 'mm'],
        ];
    }

    public function dimensionRules(array $dimensions): array
    {
        $v = $this->dimensionsForRules($dimensions);

        return [
            'h' => ['min:2', 'max:'.($v['w'] / 2)],
            'corner_lock' => ['max:'.($v['h'] * .7)],
            'front_tuck' => ['max:'.$v['h']],
        ];
    }

    public function generate(array $dimensions): array
    {
        ['l' => $l, 'w' => $w, 'h' => $h, 'corner_lock' => $ear, 'front_tuck' => $tuck] = [...$this->defaults(), ...$dimensions];
        $lid = -2 * $w - $h;
        $columns = [[-40, -$h], [-.5, -.5], [0, 0], [200, $l], [200.5, $l + .5], [240, $l + $h]];
        $rows = [
            [-257.5, $lid - $tuck], [-240, $lid], [-140, -$w - $h], [-120, -$w - $ear],
            [-100, -$w], [-80.25, -$w + $ear - .25], [-19.75, .25 - $ear], [0, 0], [20, $ear], [40, $h],
        ];

        return $this->referencedGeometry($this->key(), $columns, $rows, [
            $this->label($l / 2, -$w / 2, 'Base'),
            $this->label($l / 2, $lid + $w / 2, 'Lid'),
        ]);
    }
}
