<?php

namespace App\Services\Dielines\Templates;

use App\Services\Dielines\Geometry\PanelProfile;

class CrashLockDisplayCartonTemplate extends CrashLockCartonTemplate
{
    public function key(): string
    {
        return 'crash-lock-display-carton';
    }

    public function name(): string
    {
        return 'Crash Lock Display Carton';
    }

    public function description(): string
    {
        return 'A crash-lock carton with a perforated front opening, folding display header and semicircular finger cut.';
    }

    public function referenceUrl(): ?string
    {
        return 'https://www.diecuttemplates.com/dielines/49737/tuck-top-auto-bottom-boxes-becf-12d01';
    }

    public function defaults(): array
    {
        return ['l' => 175, 'w' => 100, 'h' => 80, 'glue_flap' => 15, 'header_height' => 87.25, 'thumb_notch' => 25];
    }

    public function advancedFields(): array
    {
        return [
            ...parent::advancedFields(),
            ['key' => 'header_height', 'label' => 'Display header height', 'default' => 87.25, 'min' => 1, 'suffix' => 'mm'],
            ['key' => 'thumb_notch', 'label' => 'Finger cut diameter', 'default' => 25, 'min' => 1, 'suffix' => 'mm'],
        ];
    }

    public function dimensionRules(array $dimensions): array
    {
        $v = $this->dimensionsForRules($dimensions);

        return [
            ...parent::dimensionRules($dimensions),
            'header_height' => ['max:'.($v['l'] - 2)],
            'thumb_notch' => ['max:'.min($v['w'] - 2, $v['h'])],
        ];
    }

    protected function projectTop(float $x, float $y, float $panelX, array $v): array
    {
        ['l' => $l, 'w' => $w, 'h' => $h, 'header_height' => $header, 'thumb_notch' => $diameter] = $v;
        if ($x >= 487.5 && $x <= 512.5 && $y > -80) {
            return [2 * $l + 1.5 * $w + ($x - 500) * $diameter / 25, -$h + $diameter / 2 + 2.5 + ($y + 65) * $diameter / 25];
        }
        if ($x < 450 || ($x === 450.0 && $y === -105.0)) {
            return [$panelX, $y < -80 ? -$h + ($y + 80) * $w / 100 : $y * $h / 80];
        }

        $rows = [
            [-269, -$h - $l - 14], [-254, -$h - $l + 1], [-167.25, -$h - $header],
            [-80.5, -$h - .5], [-80, -$h], [0, 0],
        ];

        return [$panelX, PanelProfile::station($y, $rows)];
    }
}
