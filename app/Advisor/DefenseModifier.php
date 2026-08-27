<?php

namespace App\Advisor;

final class DefenseModifier
{
    public const TABLES = [
        'LEAGUE' => [[6.0, 1], [6.5, 2], [7.0, 3]],
        'A' => [[6.0, 1], [6.5, 3], [7.0, 5], [7.5, 6]],
        'B' => [[6.0, 1], [6.25, 2], [6.5, 3], [6.75, 4], [7.0, 5], [7.25, 6]],
    ];

    /**
     * @param  list<float>  $defenderVotes
     * @param  list<array{0: float, 1: float}>|null  $tiers
     */
    public static function bonus(
        ?float $goalkeeperVote,
        array $defenderVotes,
        string $table = 'A',
        ?array $tiers = null,
        int $requiredDefenders = 4,
    ): float {
        if ($goalkeeperVote === null || count($defenderVotes) < $requiredDefenders) {
            return 0;
        }
        rsort($defenderVotes, SORT_NUMERIC);
        $average = ($goalkeeperVote + array_sum(array_slice($defenderVotes, 0, 3))) / 4;
        $bonus = 0.0;
        foreach ($tiers ?? self::TABLES[$table] as [$threshold, $value]) {
            if ($average >= $threshold) {
                $bonus = $value;
            }
        }

        return $bonus;
    }
}
