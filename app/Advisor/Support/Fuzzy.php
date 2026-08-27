<?php

namespace App\Advisor\Support;

final class Fuzzy
{
    public static function tokenSortRatio(string $left, string $right): float
    {
        return self::ratio(self::sortedTokens($left), self::sortedTokens($right));
    }

    public static function ratio(string $left, string $right): float
    {
        if ($left === $right) {
            return 100.0;
        }
        $max = max(strlen($left), strlen($right), 1);

        return round((1 - levenshtein($left, $right) / $max) * 100, 1);
    }

    private static function sortedTokens(string $value): string
    {
        $tokens = preg_split('/\s+/', trim($value)) ?: [];
        sort($tokens);

        return implode(' ', $tokens);
    }
}
