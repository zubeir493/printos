<?php

namespace App\Services\Dielines\Templates;

use App\Services\Dielines\Geometry\PanelProfile;

class CrashLockGableCartonTemplate extends CrashLockCartonTemplate
{
    public function key(): string
    {
        return 'crash-lock-gable-carton';
    }

    public function name(): string
    {
        return 'Crash Lock Gable Carton';
    }

    public function description(): string
    {
        return 'A folding carton with a pre-glued crash-lock base, a pitched roof and a tuck tongue that locks into the opposite roof panel.';
    }

    public function referenceUrl(): ?string
    {
        return 'https://www.diecuttemplates.com/dielines/48500/tuck-top-auto-bottom-boxes-becf-10b02';
    }

    public function defaults(): array
    {
        return ['l' => 100, 'w' => 50, 'h' => 200, 'glue_flap' => 13, 'roof_rise' => 100, 'tuck_flap' => 25];
    }

    public function advancedFields(): array
    {
        return [
            ...parent::advancedFields(),
            ['key' => 'roof_rise', 'label' => 'Gable roof rise', 'default' => 100, 'min' => 1, 'suffix' => 'mm'],
            ['key' => 'tuck_flap', 'label' => 'Tuck flap height', 'default' => 25, 'min' => 1, 'suffix' => 'mm'],
        ];
    }

    public function dimensionRules(array $dimensions): array
    {
        $v = $this->dimensionsForRules($dimensions);

        return [...parent::dimensionRules($dimensions), 'roof_rise' => ['min:2', 'max:'.($v['h'] - 2)], 'tuck_flap' => ['max:'.$v['w']]];
    }

    protected function projectTop(float $x, float $y, float $panelX, array $v): array
    {
        ['h' => $h, 'w' => $w, 'roof_rise' => $rise, 'tuck_flap' => $tuck] = $v;
        $rows = [
            [-277, -$h - $w - 2 - $tuck], [-252, -$h - $w - 2], [-205, -$h - 5],
            [-200, -$h], [-199, 1 - $h], [-100, $rise - $h], [0, 0],
        ];

        return [$panelX, PanelProfile::station($y, $rows)];
    }
}
