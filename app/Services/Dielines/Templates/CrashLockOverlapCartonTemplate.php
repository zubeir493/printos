<?php

namespace App\Services\Dielines\Templates;

class CrashLockOverlapCartonTemplate extends CrashLockCartonTemplate
{
    public function key(): string
    {
        return 'crash-lock-overlap-carton';
    }

    public function name(): string
    {
        return 'Crash Lock Full Overlap Carton';
    }

    public function description(): string
    {
        return 'A folding carton with a pre-glued crash-lock base and two full-depth top flaps that overlap above two dust flaps.';
    }

    public function referenceUrl(): ?string
    {
        return 'https://www.diecuttemplates.com/dielines/51410/tuck-top-auto-bottom-boxes-becf-11018';
    }

    public function defaults(): array
    {
        return ['l' => 100, 'w' => 50, 'h' => 150, 'glue_flap' => 13, 'dust_flap' => 50];
    }

    public function advancedFields(): array
    {
        return [
            ...parent::advancedFields(),
            ['key' => 'dust_flap', 'label' => 'Top dust flap depth', 'default' => 50, 'min' => 1, 'suffix' => 'mm'],
        ];
    }

    public function dimensionRules(array $dimensions): array
    {
        $v = $this->dimensionsForRules($dimensions);

        return [...parent::dimensionRules($dimensions), 'dust_flap' => ['max:'.$v['l']]];
    }

    protected function projectTop(float $x, float $y, float $panelX, array $v): array
    {
        if ($y === -200.0) {
            $dust = ($x >= 100 && $x <= 150) || $x >= 250;

            return [$panelX, -$v['h'] - (float) ($dust ? $v['dust_flap'] : $v['w'])];
        }

        if ($y >= -150) {
            return [$panelX, $y * $v['h'] / 150];
        }

        return [$panelX, $y + 150 - $v['h']];
    }
}
