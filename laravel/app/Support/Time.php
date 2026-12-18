<?php

namespace App\Support;

use Carbon\CarbonImmutable;

/** Instants are stored as UTC DATETIME(6) strings; local schedules use the gym time zone. */
final class Time
{
    public static function now(): CarbonImmutable
    {
        return CarbonImmutable::now('UTC');
    }

    public static function db(\DateTimeInterface $instant): string
    {
        return CarbonImmutable::instance($instant)->utc()->format('Y-m-d H:i:s.u');
    }

    public static function stamp(): string
    {
        return self::db(self::now());
    }

    public static function parse(string $stored): CarbonImmutable
    {
        return CarbonImmutable::parse($stored, 'UTC');
    }

    /** JSON representation of an instant, as System.Text.Json writes a UTC DateTime. */
    public static function iso(\DateTimeInterface|string|null $instant): ?string
    {
        if ($instant === null) {
            return null;
        }
        $value = is_string($instant) ? self::parse($instant) : CarbonImmutable::instance($instant)->utc();
        $fraction = rtrim($value->format('u'), '0');

        return $value->format('Y-m-d\TH:i:s').($fraction === '' ? '' : ".$fraction").'Z';
    }

    /** TimeOnly JSON representation: HH:mm:ss[.fraction]. */
    public static function clock(?string $time): ?string
    {
        if ($time === null || ! str_contains($time, '.')) {
            return $time;
        }

        return rtrim(rtrim($time, '0'), '.');
    }

    public static function zone(): string
    {
        return GymConfig::text('timezone');
    }

    public static function today(): string
    {
        return self::now()->setTimezone(self::zone())->format('Y-m-d');
    }

    /** Local gym date and time converted to a UTC instant. */
    public static function toUtc(string $date, string $time): CarbonImmutable
    {
        return CarbonImmutable::parse("$date $time", self::zone())->utc();
    }

    /** Calendar arithmetic on Y-m-d strings (no time zone involved). */
    public static function day(string $date): CarbonImmutable
    {
        return CarbonImmutable::createFromFormat('!Y-m-d', $date, 'UTC');
    }

    public static function addDays(string $date, int $days): string
    {
        return self::day($date)->addDays($days)->format('Y-m-d');
    }

    /** 0 = Sunday, as System.DayOfWeek. */
    public static function weekday(string $date): int
    {
        return (int) self::day($date)->format('w');
    }
}
