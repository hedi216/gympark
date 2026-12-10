<?php

namespace App\Support;

use Normalizer;

final class Str
{
    /** String.Trim(): Unicode white space, not only ASCII. */
    public static function trim(?string $value): string
    {
        return preg_replace('/^[\s\p{Z}]+|[\s\p{Z}]+$/u', '', $value ?? '') ?? '';
    }

    public static function blank(?string $value): bool
    {
        return self::trim($value) === '';
    }

    public static function lower(string $value): string
    {
        return mb_strtolower($value, 'UTF-8');
    }

    public static function normalizeEmail(string $email): string
    {
        return mb_convert_case(self::trim($email), MB_CASE_UPPER_SIMPLE, 'UTF-8');
    }

    /** Accent-free, lower-case, dot separated form used for usernames and account search. */
    public static function slug(string $value): string
    {
        $decomposed = Normalizer::normalize($value, Normalizer::FORM_D) ?: $value;
        $plain = preg_replace('/\p{Mn}+/u', '', $decomposed) ?? '';

        return trim(preg_replace('/[^a-z0-9]+/', '.', self::lower($plain)) ?? '', '.');
    }
}
