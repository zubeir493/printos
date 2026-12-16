<?php

namespace App\Services\Costing;

use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use InvalidArgumentException;

class EstimateArithmetic
{
    public static function amount(float|int|string $quantity, float|int|string $rate): float
    {
        return BigDecimal::of((string) $quantity)->multipliedBy((string) $rate)
            ->toScale(2, RoundingMode::HALF_UP)->toFloat();
    }

    /** @param array<int, float|int|string> $amounts */
    public static function sum(array $amounts): float
    {
        $total = BigDecimal::zero();
        foreach ($amounts as $amount) {
            $total = $total->plus((string) $amount);
        }

        return $total->toScale(2, RoundingMode::HALF_UP)->toFloat();
    }

    public static function sellingPrice(float $cost, float $percent, string $mode): float
    {
        $percentDecimal = BigDecimal::of((string) $percent);
        $costDecimal = BigDecimal::of((string) $cost);

        if ($mode !== 'markup') {
            if ($percentDecimal->isNegative() || $percentDecimal->isGreaterThanOrEqualTo(100)) {
                throw new InvalidArgumentException('Margin percentage must be greater than or equal to 0 and strictly less than 100.');
            }

            $marginRatio = $percentDecimal->dividedBy(100, 20, RoundingMode::HALF_UP);
            $divisor = BigDecimal::one()->minus($marginRatio);

            if (! $divisor->isPositive()) {
                throw new InvalidArgumentException('Margin percentage must be strictly less than 100.');
            }

            return $costDecimal->dividedBy($divisor, 10, RoundingMode::HALF_UP)
                ->toScale(2, RoundingMode::HALF_UP)
                ->toFloat();
        }

        $markupRatio = $percentDecimal->dividedBy(100, 10, RoundingMode::HALF_UP);

        return $costDecimal->multipliedBy($markupRatio->plus(1))
            ->toScale(2, RoundingMode::HALF_UP)
            ->toFloat();
    }
}
