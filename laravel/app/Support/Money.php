<?php

namespace App\Support;

/** TND amounts travel as strings with exactly three decimals ("200.000"); floats are never used for money. */
final class Money
{
    public const MAX = '9999999999.999';

    /** Accepts 200, 200.5, "200,500" or "200.500"; null when the value is not a valid positive TND amount. */
    public static function parse(mixed $value): ?string
    {
        if (is_int($value)) {
            $value = (string) $value;
        } elseif (is_float($value)) {
            $value = rtrim(rtrim(sprintf('%.6F', $value), '0'), '.');
        }
        if (! is_string($value)) {
            return null;
        }
        $value = str_replace(',', '.', trim($value));
        if (! preg_match('/^(\d{1,10})(?:\.(\d{1,3}))?$/D', $value, $m)) {
            return null;
        }
        $normalized = $m[1].'.'.str_pad($m[2] ?? '', 3, '0');
        if (self::millimes($normalized) <= 0 || self::millimes($normalized) > self::millimes(self::MAX)) {
            return null;
        }

        return $normalized;
    }

    /** "200,000 TND" (French decimal comma, space between thousands). */
    public static function format(string|int|float $amount): string
    {
        return number_format((float) $amount, 3, ',', "\u{00A0}").' TND';
    }

    /** Integer millimes, so sums never go through floating point. */
    public static function millimes(string $amount): int
    {
        [$whole, $decimals] = array_pad(explode('.', $amount), 2, '0');

        return (int) $whole * 1000 + (int) str_pad(substr($decimals, 0, 3), 3, '0');
    }

    public static function fromMillimes(int $millimes): string
    {
        return intdiv($millimes, 1000).'.'.str_pad((string) ($millimes % 1000), 3, '0', STR_PAD_LEFT);
    }
}
