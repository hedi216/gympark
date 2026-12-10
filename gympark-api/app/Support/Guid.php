<?php

namespace App\Support;

final class Guid
{
    public const EMPTY = '00000000-0000-0000-0000-000000000000';

    public const PATTERN = '[0-9a-fA-F]{8}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{12}';

    public static function create(): string
    {
        return (string) \Illuminate\Support\Str::uuid();
    }

    public static function valid(mixed $value): bool
    {
        return is_string($value) && preg_match('/^'.self::PATTERN.'$/D', $value) === 1;
    }
}
