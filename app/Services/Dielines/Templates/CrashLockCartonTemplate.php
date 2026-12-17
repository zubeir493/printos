<?php

namespace App\Services\Dielines\Templates;

use App\Services\Dielines\Concerns\BuildsPrecisionGeometry;
use App\Services\Dielines\DielineTemplateContract;
use App\Services\Dielines\Geometry\PanelProfile;

abstract class CrashLockCartonTemplate implements DielineTemplateContract
{
    use BuildsPrecisionGeometry;

    public function referenceDrawingUrl(): ?string
    {
        return $this->referenceUrl().'#svg';
    }

    public function advancedFields(): array
    {
        return [
            ['key' => 'glue_flap', 'label' => 'Side seam width', 'default' => $this->defaults()['glue_flap'], 'min' => 1, 'suffix' => 'mm'],
        ];
    }

    public function dimensionRules(array $dimensions): array
    {
        $v = $this->dimensionsForRules($dimensions);

        return ['w' => ['min:8', 'max:'.$v['l']], 'h' => ['min:4'], 'glue_flap' => ['max:'.($v['w'] / 2)]];
    }

    public function generate(array $dimensions): array
    {
        $v = [...$this->defaults(), ...$dimensions];
        ['l' => $l, 'w' => $w, 'h' => $h, 'glue_flap' => $glue] = $v;
        ['l' => $length, 'w' => $width, 'glue_flap' => $seam] = $this->defaults();
        $back = $length + $width;
        $columns = [
            [-$seam, -$glue], [0, 0], [$length, $l], [$back, $l + $w],
            [$back + $length, 2 * $l + $w], [2 * $back - .5, 2 * ($l + $w) - .5],
        ];
        // Keep each crash fold at 45 degrees when the long and short panels resize independently.
        $bottom = [
            [0, 0], [$length - $width / 2, $l - $w / 2], [$length, $l],
            [$back, $l + $w], [$back + $length - $width / 2, 2 * $l + $w / 2],
            [$back + $length, 2 * $l + $w], [2 * $back - .5, 2 * ($l + $w) - .5],
        ];
        $layers = (new PanelProfile)->project($this->key(), function (float $x, float $y) use ($columns, $bottom, $w, $width, $v): array {
            if ($y >= -.25 && $x >= 0) {
                return [PanelProfile::station($x, $bottom), $y * $w / $width];
            }

            return $this->projectTop($x, $y, PanelProfile::station($x, $columns), $v);
        });

        $layers['glue'][] = ['points' => [
            ['x' => -.9 * $glue, 'y' => -.8 * $h],
            ['x' => -.1 * $glue, 'y' => -.9 * $h],
            ['x' => -.1 * $glue, 'y' => -.15 * $h],
            ['x' => -.9 * $glue, 'y' => -.25 * $h],
        ]];
        foreach ([$l, 2 * $l + $w] as $edge) {
            $layers['glue'][] = ['points' => [
                ['x' => $edge - .09 * $w, 'y' => .25 * $w],
                ['x' => $edge - .09 * $w, 'y' => .57 * $w],
                ['x' => $edge - .4 * $w, 'y' => .5 * $w],
            ]];
        }

        return $this->panelGeometry([$layers], [
            $this->label($l / 2, -$h / 3, 'Front'),
            $this->label(1.5 * $l + $w, -$h / 3, 'Back'),
        ]);
    }

    /**
     * @param  array<string, float|int>  $v
     * @return array{float, float}
     */
    abstract protected function projectTop(float $x, float $y, float $panelX, array $v): array;
}
