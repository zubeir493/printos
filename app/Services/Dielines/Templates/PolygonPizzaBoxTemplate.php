<?php

namespace App\Services\Dielines\Templates;

use App\Services\Dielines\Concerns\BuildsPrecisionGeometry;
use App\Services\Dielines\DielineTemplateContract;

abstract class PolygonPizzaBoxTemplate implements DielineTemplateContract
{
    use BuildsPrecisionGeometry;

    public function referenceDrawingUrl(): ?string
    {
        return $this->referenceUrl();
    }

    public function dimensionRules(array $dimensions): array
    {
        $v = $this->dimensionsForRules($dimensions);

        return [
            'h' => ['min:3', 'max:'.(min($v['l'], $v['w']) / 3)],
            'side_tuck' => ['max:'.$v['h']],
        ];
    }
}
