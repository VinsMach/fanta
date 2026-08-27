<?php

namespace App\Advisor;

use Random\Engine\Mt19937;
use Random\Randomizer;

final class RandomEngine
{
    private Randomizer $randomizer;

    private ?float $spare = null;

    public function __construct(int $seed)
    {
        $this->randomizer = new Randomizer(new Mt19937($seed));
    }

    public function random(): float
    {
        return $this->randomizer->getInt(0, 2_147_483_647) / 2_147_483_647;
    }

    public function normal(float $mean, float $std): float
    {
        if ($this->spare !== null) {
            $value = $this->spare;
            $this->spare = null;

            return $mean + $std * $value;
        }
        $u1 = max($this->random(), 1e-12);
        $u2 = $this->random();
        $mag = sqrt(-2.0 * log($u1));
        $this->spare = $mag * sin(2.0 * M_PI * $u2);

        return $mean + $std * $mag * cos(2.0 * M_PI * $u2);
    }

    public function poisson(float $lambda): int
    {
        if ($lambda <= 0) {
            return 0;
        }
        $limit = exp(-$lambda);
        $k = 0;
        $p = 1.0;
        do {
            $k++;
            $p *= $this->random();
        } while ($p > $limit);

        return $k - 1;
    }
}
