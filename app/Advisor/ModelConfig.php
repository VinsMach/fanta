<?php

namespace App\Advisor;

final class ModelConfig
{
    /**
     * @param  array{0: float, 1: float, 2: float}  $historyWeights
     * @param  array<string, float>  $defaultStd
     */
    public function __construct(
        public readonly int $seasonDays = 38,
        public readonly array $historyWeights = [0.6, 0.3, 0.1],
        public readonly float $europeanRotationDiscount = 0.90,
        public readonly array $defaultStd = ['P' => 0.65, 'D' => 0.75, 'C' => 0.85, 'A' => 0.90],
    ) {}
}
