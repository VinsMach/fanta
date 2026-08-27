<?php

namespace App\Advisor\Support;

final class Text
{
    public static function normalize(mixed $value): string
    {
        $value = \Normalizer::normalize((string) $value, \Normalizer::FORM_KD) ?: (string) $value;
        $value = preg_replace('/\p{Mn}/u', '', mb_strtolower($value)) ?? $value;
        $value = preg_replace('/[^a-z0-9\s-]/', '', $value) ?? $value;

        return trim(preg_replace('/\s+/', ' ', $value) ?? $value);
    }

    public static function isBlank(mixed $value): bool
    {
        return trim((string) $value) === '';
    }
}
